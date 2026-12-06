<?php

namespace App\Controller;

use App\Entity\AffecterUser;
use App\Entity\ConseillerPartie;
use App\Entity\Dossier;
use App\Entity\User;
use App\Repository\DossierRepository;
use App\Repository\UserDossierRepository;
use App\Service\CodeGenerator;
use App\Service\MailService;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Remise du code de suivi au défendeur par le greffe.
 *
 * Le requérant ne connaît en général ni l'email ni le téléphone du défendeur : c'est le greffier qui
 * le joint (par téléphone, lui ou son avocat) et lui remet son code, par email ou en le dictant ;
 * à défaut, il imprime un avis à envoyer par courrier ou par huissier.
 */
#[Route(path: '/greffier/dossiers/code-defendeur')]
#[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
class CodeDefendeurController extends AbstractController
{
    /** Préfixe du motif des traces de remise (table affecter_user, sans modification de schéma). */
    public const MOTIF_REMISE = 'CODE DE SUIVI REMIS AU DEFENDEUR';

    private const CANAUX = [
        'Appel téléphonique' => 'téléphone',
        'Courrier ou huissier (avis imprimé)' => 'avis imprimé',
    ];

    #[Route(path: '/{id}', name: 'greffier_code_defendeur', methods: ['GET', 'POST'])]
    public function remettre(
        Request $request,
        Dossier $dossier,
        DossierRepository $dossierRepository,
        UserDossierRepository $userDossierRepository,
        CodeGenerator $codeGenerator,
        EntityManagerInterface $em,
        MailService $mailService,
        LoggerInterface $logger,
    ): Response {
        $this->verifierGreffier($dossier, $userDossierRepository);
        $this->attribuerCode($dossier, $dossierRepository, $codeGenerator, $em);

        $form = $this->createFormBuilder()
            ->add('qualite', ChoiceType::class, [
                'label' => 'Personne jointe',
                'choices' => ['Le défendeur' => 'defendeur', 'Son avocat' => 'avocat'],
                'expanded' => true,
                'data' => 'defendeur',
            ])
            ->add('nomAvocat', TextType::class, ['label' => 'Nom de l\'avocat (si c\'est l\'avocat)', 'required' => false])
            ->add('telephone', TextType::class, ['label' => 'Téléphone', 'required' => false])
            ->add('email', EmailType::class, [
                'label' => 'Email (le code y est envoyé)',
                'required' => false,
                'constraints' => [new Email(message: 'Adresse email invalide.')],
            ])
            ->add('canal', ChoiceType::class, [
                'label' => 'Remise du code',
                'choices' => self::CANAUX,
                'constraints' => [new NotBlank()],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $donnees = $form->getData();
            $email = trim((string) $donnees['email']) ?: null;
            $telephone = trim((string) $donnees['telephone']) ?: null;
            $nomAvocat = trim((string) $donnees['nomAvocat']) ?: null;

            // Les coordonnées obtenues servent aux avis suivants (communication des conclusions, audience).
            $joint = $this->enregistrerCoordonnees($dossier, $donnees['qualite'], $nomAvocat, $email, $telephone, $em);

            $envoye = false;
            if ($email) {
                try {
                    $mailService->sendEmail($email, 'Votre code de suivi — dossier ' . $dossier->getReferenceDossier(), 'notification_simple.html.twig', [
                        'titre' => 'Votre accès au dossier ' . $dossier->getReferenceDossier(),
                        'lignes' => $this->instructions($dossier),
                        'code' => CodeGenerator::formater($dossier->getCodeSuiviDefendeur()),
                        'lien' => $this->generateUrl('front_recours_status', [], UrlGeneratorInterface::ABSOLUTE_URL),
                        'libelle_lien' => 'Suivre mon dossier',
                    ]);
                    $envoye = true;
                } catch (\Throwable $e) {
                    $logger->error('Code de suivi du défendeur non envoyé', ['dossier' => (string) $dossier->getId(), 'exception' => $e]);
                    $this->addFlash('warning', 'L\'email n\'a pas pu être envoyé : dictez le code ou imprimez l\'avis.');
                }
            }

            /** @var User $greffier */
            $greffier = $this->getUser();
            $trace = (new AffecterUser())
                ->setDossier($dossier)
                ->setExpediteur($greffier)
                ->setDateAffection(new \DateTime())
                ->setMotif(mb_substr(self::MOTIF_REMISE . ' : ' . $donnees['canal'] . ' — ' . $joint
                    . ($envoye ? ' — code envoyé à ' . $email : ''), 0, 255));
            $em->persist($trace);
            $em->flush();

            $this->addFlash('success', $envoye
                ? 'Le code a été envoyé à ' . $email . '.'
                : 'La remise du code est enregistrée.');

            return $this->redirectToRoute('greffier_code_defendeur', ['id' => $dossier->getId()]);
        }

        $defendeur = $dossier->getDefendeur();

        return $this->render('greffe/code_defendeur.html.twig', [
            'dossier' => $dossier,
            'defendeur' => $defendeur,
            'avocats' => $defendeur ? $defendeur->getConseiller() : [],
            'code' => CodeGenerator::formater($dossier->getCodeSuiviDefendeur()),
            'remises' => array_filter($dossier->getAffecterUsers()->toArray(), fn (AffecterUser $a) => str_starts_with((string) $a->getMotif(), self::MOTIF_REMISE)),
            'form' => $form->createView(),
        ]);
    }

    /** Avis imprimable portant le code, à remettre par courrier ou par huissier quand le défendeur n'est pas joignable. */
    #[Route(path: '/{id}/avis', name: 'greffier_code_defendeur_avis', methods: ['GET'])]
    public function avis(Dossier $dossier, DossierRepository $dossierRepository, UserDossierRepository $userDossierRepository, CodeGenerator $codeGenerator, EntityManagerInterface $em): Response
    {
        $this->verifierGreffier($dossier, $userDossierRepository);
        $this->attribuerCode($dossier, $dossierRepository, $codeGenerator, $em);

        $logo = $this->getParameter('kernel.project_dir') . '/public/assets/images/logo.png';
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->renderView('pdfs/avis_code_defendeur.html.twig', [
            'dossier' => $dossier,
            'code' => CodeGenerator::formater($dossier->getCodeSuiviDefendeur()),
            'lignes' => $this->instructions($dossier),
            'lien' => $this->generateUrl('front_recours_status', [], UrlGeneratorInterface::ABSOLUTE_URL),
            // Logo intégré au document : pas de téléchargement externe pendant la génération.
            'logo' => is_file($logo) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logo)) : null,
        ]));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="avis-code-defendeur.pdf"',
        ]);
    }

    /** Seuls le greffier du dossier et le greffier en chef remettent le code. */
    private function verifierGreffier(Dossier $dossier, UserDossierRepository $userDossierRepository): void
    {
        if ($this->isGranted('ROLE_GREFFIER_EN_CHEF')) {
            return;
        }
        if (!$userDossierRepository->findOneBy(['dossier' => $dossier, 'user' => $this->getUser(), 'profil' => 'GREFFIER'])) {
            throw $this->createAccessDeniedException('Vous n\'êtes pas le greffier de ce dossier.');
        }
    }

    private function attribuerCode(Dossier $dossier, DossierRepository $dossierRepository, CodeGenerator $codeGenerator, EntityManagerInterface $em): void
    {
        if (!$dossier->getCodeSuiviDefendeur()) {
            $dossier->setCodeSuiviDefendeur($dossierRepository->genererCodeSuivi($codeGenerator));
            $em->flush();
        }
    }

    /** Met à jour la fiche du défendeur ou de son avocat ; renvoie la description de la personne jointe. */
    private function enregistrerCoordonnees(Dossier $dossier, string $qualite, ?string $nomAvocat, ?string $email, ?string $telephone, EntityManagerInterface $em): string
    {
        $defendeur = $dossier->getDefendeur();
        if (!$defendeur) {
            return $qualite === 'avocat' ? 'avocat ' . ($nomAvocat ?? '') : 'défendeur';
        }

        if ($qualite === 'defendeur') {
            if ($email) {
                $defendeur->setEmail($email);
            }
            if ($telephone) {
                $defendeur->setTelephone($telephone);
            }

            return 'défendeur';
        }

        // Avocat : fiche existante retrouvée par son email ou son nom, sinon créée.
        $avocat = null;
        foreach ($defendeur->getConseiller() as $conseiller) {
            if (($email && strcasecmp((string) $conseiller->getEmail(), $email) === 0)
                || ($nomAvocat && strcasecmp((string) $conseiller->getNomAvocat(), $nomAvocat) === 0)) {
                $avocat = $conseiller;
                break;
            }
        }
        if (!$avocat) {
            $avocat = (new ConseillerPartie())->setNomAvocat($nomAvocat)->setPartie($defendeur);
            $avocat->setCreatedAt(new \DateTime());
            $em->persist($avocat);
        }
        if ($email) {
            $avocat->setEmail($email);
        }
        if ($telephone) {
            $avocat->setTelephone($telephone);
        }

        return 'avocat ' . trim(($avocat->getNomAvocat() ?? '') . ' ' . ($avocat->getPrenomAvocat() ?? ''));
    }

    /** @return string[] */
    private function instructions(Dossier $dossier): array
    {
        return [
            'Un recours a été formé devant la Cour suprême contre une décision vous concernant (dossier ' . $dossier->getReferenceDossier() . ').',
            'Ce code de suivi vous permet, à vous ou à votre avocat, de suivre le dossier en ligne, d\'y lire le mémoire ampliatif du requérant et d\'y déposer votre mémoire en défense, puis vos observations, dans les délais.',
            'Rendez-vous sur la page « Suivre mon dossier » de la plateforme e-Arrêt et saisissez le code ci-dessous. Conservez-le : il est personnel.',
        ];
    }
}
