<?php

namespace App\Controller;

use App\Entity\Dossier;
use App\Entity\User;
use App\Entity\UserDossier;
use App\Form\AffectationGreffierRapporteurType;
use App\Repository\DossierRepository;
use App\Repository\SectionRepository;
use App\Repository\StructureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Le président de section reçoit du président de chambre les dossiers ouverts et désigne
 * le greffier et le conseiller rapporteur. Le président de chambre qui a gardé un dossier
 * fait cette désignation lui-même, depuis le même écran.
 */
#[Route(path: '/president-section/dossiers')]
#[IsGranted(new Expression('is_granted("ROLE_PRESIDENT_DE_SECTION") or is_granted("ROLE_PCA") or is_granted("ROLE_PCJ")'))]
class PresidentSectionController extends AbstractController
{
    #[Route(path: '/', name: 'ps_dossiers', methods: ['GET'])]
    public function index(DossierRepository $dossierRepository): Response
    {
        /** @var User $moi */
        $moi = $this->getUser();

        $candidats = $dossierRepository->createQueryBuilder('d')
            ->innerJoin('d.affecterUsers', 't')
            ->where('t.motif = :motif')
            ->andWhere('t.destinataire = :moi')
            ->andWhere('d.etatDossier = :ouvert')
            ->setParameter('motif', PresidentChambreController::MOTIF_TRANSMISSION_SECTION)
            ->setParameter('moi', $moi->getId()->toBinary())
            ->setParameter('ouvert', 'OUVERT')
            ->orderBy('d.dateOuverture', 'DESC')
            ->getQuery()
            ->getResult();

        // Un dossier peut avoir été retransmis : seule la dernière transmission compte.
        $dossiers = array_values(array_filter(
            array_unique($candidats, SORT_REGULAR),
            fn (Dossier $d) => $this->presidentDesigne($d)?->getId()->equals($moi->getId())
        ));

        return $this->render('president_section/index.html.twig', [
            'dossiers' => $dossiers,
        ]);
    }

    #[Route(path: '/affectation/{id}', name: 'ps_affectation', methods: ['GET', 'POST'])]
    public function affectation(
        Request $request,
        Dossier $dossier,
        EntityManagerInterface $em,
        MailerInterface $mailer,
        StructureRepository $structureRepository,
        SectionRepository $sectionRepository,
        LoggerInterface $logger,
    ): Response {
        /** @var User $moi */
        $moi = $this->getUser();

        if (!$this->presidentDesigne($dossier)?->getId()->equals($moi->getId())) {
            throw $this->createAccessDeniedException('Ce dossier ne vous a pas été transmis.');
        }
        $affectation = $dossier->getAffecterSection();
        if (!$affectation || $dossier->getEtatDossier() !== 'OUVERT') {
            throw $this->createNotFoundException('Ce dossier n\'attend pas de désignation.');
        }
        if ($affectation->getConseillerRapporteur()) {
            $this->addFlash('error', 'Le greffier et le rapporteur de ce dossier sont déjà désignés.');
            return $this->redirectToRoute('ps_dossiers');
        }

        $form = $this->createForm(AffectationGreffierRapporteurType::class, $affectation, [
            'chambre' => $dossier->getStructure(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $membres = [];
            foreach ([
                'CONSEILLER RAPPORTEUR' => $affectation->getConseillerRapporteur(),
                'GREFFIER' => $affectation->getGreffier(),
            ] as $profil => $user) {
                $membre = (new UserDossier())->setDossier($dossier)->setUser($user)->setProfil($profil);
                $em->persist($membre);
                $membres[] = $membre;
            }
            $affectation->setDateAffectation(new \DateTime());
            // Les listes du rapporteur et du greffier ne retiennent que les dossiers autorisés.
            $dossier->setAutorisation(true);
            $em->flush();

            try {
                $this->envoyerNoteAffectation($dossier, $affectation, $membres, $mailer, $structureRepository, $sectionRepository);
            } catch (\Throwable $e) {
                $logger->error('Note d\'affectation non envoyée', ['dossier' => (string) $dossier->getId(), 'exception' => $e]);
                $this->addFlash('warning', 'Affectation enregistrée, mais la note d\'affectation n\'a pas pu être envoyée par email.');
            }

            $this->addFlash('success', 'Le dossier a été affecté à ' . $affectation->getConseillerRapporteur()->getUserInformations()
                . ' (rapporteur) et ' . $affectation->getGreffier()->getUserInformations() . ' (greffier).');

            return $this->redirectToRoute('ps_dossiers');
        }

        return $this->render('president_section/affectation.html.twig', [
            'dossier' => $dossier,
            'affectation' => $affectation,
            'form' => $form->createView(),
        ]);
    }

    /**
     * Président de section désigné par la dernière transmission du président de chambre.
     */
    private function presidentDesigne(Dossier $dossier): ?User
    {
        $derniere = null;
        foreach ($dossier->getAffecterUsers() as $transmission) {
            if ($transmission->getMotif() !== PresidentChambreController::MOTIF_TRANSMISSION_SECTION) {
                continue;
            }
            if (!$derniere || $transmission->getDateAffection() >= $derniere->getDateAffection()) {
                $derniere = $transmission;
            }
        }

        return $derniere?->getDestinataire();
    }

    /**
     * Note d'affectation (PDF) envoyée au rapporteur et au greffier désignés.
     *
     * @param UserDossier[] $membres
     */
    private function envoyerNoteAffectation(Dossier $dossier, $affectation, array $membres, MailerInterface $mailer, StructureRepository $structureRepository, SectionRepository $sectionRepository): void
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->renderView('pdfs/ajout_membre_pdf.html.twig', [
            'dossier' => $dossier,
            'affecterSections' => $affectation,
            'userDossiers' => $membres,
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdf = $dompdf->output();

        $structures = $structureRepository->findAll();
        $sections = $sectionRepository->findAll();

        foreach ($membres as $membre) {
            $mailer->send((new TemplatedEmail())
                ->from(new Address($this->getParameter('app.mail_expediteur'), 'Cour suprême'))
                ->to(new Address($membre->getUser()->getUserIdentifier()))
                ->subject('Alerte affectation d\'un nouveau dossier')
                ->htmlTemplate('mailer/ajout_membre.html.twig')
                ->context([
                    'destinataire' => $membre->getUser()->getUserInformations(),
                    'profile' => $membre->getProfil(),
                    'dossier' => $dossier,
                    'structure' => $structures,
                    'section' => $sections,
                    'lien_login' => $this->generateUrl('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL),
                ])
                ->attach($pdf, 'AffectationDossier.pdf', 'application/pdf'));
        }
    }
}
