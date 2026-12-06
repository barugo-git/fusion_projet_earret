<?php

namespace App\Controller;

use App\Entity\AffecterUser;
use App\Entity\Audience;
use App\Entity\Dossier;
use App\Entity\Mouvement;
use App\Entity\RenvoiInstruction;
use App\Entity\User;
use App\Form\RenvoiInstructionType;
use App\Repository\RenvoiInstructionRepository;
use App\Repository\StatutRepository;
use App\Repository\UserDossierRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Renvoi d'un dossier à l'instruction décidé en audience (pratique de la Cour, hors manuel de procédures).
 *
 * 1. Le greffier du dossier enregistre la décision de la formation : le dossier sort du rôle et revient,
 *    instruction rouverte, au même conseiller rapporteur.
 * 2. Le rapporteur ordonne la communication de la pièce (mesure d'instruction exécutée par le greffe).
 * 3. Les mesures terminées, il remet le dossier au rôle : le dossier retrouve l'état qu'il avait avant
 *    l'audience, avec le rapport et les conclusions du Parquet général déjà déposés.
 */
class RenvoiInstructionController extends AbstractController
{
    public const STATUT_RENVOI = 'Dossier renvoyé à l\'instruction';
    private const ETAT_AUDIENCE = 'AUDIENCE';
    private const ETAT_INSTRUCTION = 'OUVERT';
    /** État rétabli au retour au rôle : accepté par la mise au rôle des deux chambres (voir AudienceType). */
    private const ETAT_RETOUR_ROLE = 'AVIS GREFFE';

    #[Route(path: '/greffier/dossiers/renvoi-instruction/{id}', name: 'greffier_renvoi_instruction', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_GREFFIER')]
    public function renvoyer(
        Request $request,
        Dossier $dossier,
        UserDossierRepository $userDossierRepository,
        RenvoiInstructionRepository $renvoiRepository,
        StatutRepository $statutRepository,
        EntityManagerInterface $em,
    ): Response {
        if (!$userDossierRepository->findOneBy(['dossier' => $dossier, 'user' => $this->getUser(), 'profil' => 'GREFFIER'])) {
            throw $this->createAccessDeniedException('Seul le greffier du dossier enregistre un renvoi à l\'instruction.');
        }
        if ($dossier->getEtatDossier() !== self::ETAT_AUDIENCE) {
            $this->addFlash('error', 'Seul un dossier inscrit au rôle d\'une audience peut être renvoyé à l\'instruction.');
            return $this->redirectToRoute('greffier_audience_dossier');
        }
        $rapporteur = $dossier->getAffecterSection()?->getConseillerRapporteur();
        if (!$rapporteur) {
            $this->addFlash('error', 'Aucun conseiller rapporteur n\'est désigné sur ce dossier : le renvoi est impossible.');
            return $this->redirectToRoute('greffier_audience_dossier');
        }

        $renvoi = (new RenvoiInstruction())->setDossier($dossier)->setAudience($this->derniereAudience($dossier));
        $form = $this->createForm(RenvoiInstructionType::class, $renvoi);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $renvoi->setEnregistrePar($this->getUser());
            $renvoi->setEtatAvant(self::ETAT_RETOUR_ROLE);
            $renvoi->setStatutAvant($dossier->getStatut());
            $em->persist($renvoi);

            // Instruction rouverte : le dossier réapparaît dans la liste du rapporteur, qui peut prescrire des mesures.
            $dossier->setEtatDossier(self::ETAT_INSTRUCTION);
            $dossier->setFinMesuresInstruction(false);
            $dossier->setFinMesuresInstructionAt(null);
            $dossier->setStatut(self::STATUT_RENVOI);
            // Le rôle publié ne vaut plus pour ce dossier : il pourra figurer sur un nouveau calendrier.
            $dossier->setCalendrier(null);

            $mouvement = new Mouvement();
            $mouvement->setDossier($dossier);
            $mouvement->setUser($this->getUser());
            $mouvement->setDateMouvement(new \DateTime());
            $mouvement->setStatut($statutRepository->findOneBy(['libelle' => self::STATUT_RENVOI]));
            $em->persist($mouvement);

            $this->tracer($dossier, $rapporteur, 'RENVOI A L\'INSTRUCTION : ' . $renvoi->getPiecesNonRecues(), $em);
            $em->flush();

            $this->addFlash('success', sprintf(
                'Le dossier %s est renvoyé à l\'instruction. Il revient chez %s, qui ordonnera la communication de la pièce puis le remettra au rôle.',
                $dossier->getReferenceDossier(),
                $rapporteur->getFullName() ?: 'le conseiller rapporteur',
            ));

            return $this->redirectToRoute('greffier_audience_dossier');
        }

        return $this->render('greffe/renvoi_instruction.html.twig', [
            'dossier' => $dossier,
            'rapporteur' => $rapporteur,
            'form' => $form,
            'historique' => $renvoiRepository->historique($dossier),
        ]);
    }

    #[Route(path: '/conseiller-rapporteur/remise-au-role/{id}', name: 'cr_remise_au_role', methods: ['POST'])]
    #[IsGranted('ROLE_CONSEILLER')]
    public function remettreAuRole(
        Request $request,
        Dossier $dossier,
        UserDossierRepository $userDossierRepository,
        RenvoiInstructionRepository $renvoiRepository,
        EntityManagerInterface $em,
    ): Response {
        if (!$userDossierRepository->findOneBy(['dossier' => $dossier, 'user' => $this->getUser(), 'profil' => 'CONSEILLER RAPPORTEUR'])) {
            throw $this->createAccessDeniedException('Vous n\'êtes pas le rapporteur de ce dossier.');
        }
        $renvoi = $renvoiRepository->enCours($dossier);

        $refus = match (true) {
            !$this->isCsrfTokenValid('remise-role' . $dossier->getId(), (string) $request->request->get('_token')) => 'Jeton de sécurité invalide, recommencez.',
            $renvoi === null || $dossier->getEtatDossier() !== self::ETAT_INSTRUCTION => 'Ce dossier n\'est pas en renvoi à l\'instruction.',
            self::mesuresDepuis($dossier, $renvoi) === [] => 'Ordonnez d\'abord la communication de la pièce (' . $renvoi->getPiecesNonRecues() . ') par une mesure d\'instruction.',
            $dossier->getMesuresNonTerminees() !== [] => 'Le greffe n\'a pas encore terminé toutes les mesures d\'instruction de ce dossier.',
            default => null,
        };
        if ($refus) {
            $this->addFlash('error', $refus);
            return $this->redirectToRoute('app_conseiller_rapporteur');
        }

        $dossier->setEtatDossier($renvoi->getEtatAvant());
        $dossier->setStatut($renvoi->getStatutAvant());
        $dossier->setFinMesuresInstruction(true);
        $dossier->setFinMesuresInstructionAt(new \DateTime());
        $renvoi->marquerRetourAuRole($this->getUser());

        $greffier = $dossier->getAffecterSection()?->getGreffier();
        if ($greffier) {
            $this->tracer($dossier, $greffier, 'REMISE AU ROLE APRES RENVOI A L\'INSTRUCTION', $em);
        }
        $em->flush();

        $this->addFlash('success', 'Le dossier ' . $dossier->getReferenceDossier() . ' est remis au rôle : le greffier peut le programmer à une nouvelle audience.');

        return $this->redirectToRoute('app_conseiller_rapporteur');
    }

    /** @return \App\Entity\MesuresInstructions[] mesures prescrites depuis le renvoi */
    public static function mesuresDepuis(Dossier $dossier, RenvoiInstruction $renvoi): array
    {
        return array_values(array_filter(
            $dossier->getMesuresInstructions()->toArray(),
            static fn ($m) => $m->getCreatedAt() !== null && $m->getCreatedAt() >= $renvoi->getCreatedAt(),
        ));
    }

    private function derniereAudience(Dossier $dossier): ?Audience
    {
        $audiences = $dossier->getAudience()->toArray();
        usort($audiences, static fn (Audience $a, Audience $b) => ($b->getDateAudience() <=> $a->getDateAudience()));

        return $audiences[0] ?? null;
    }

    private function tracer(Dossier $dossier, User $destinataire, string $motif, EntityManagerInterface $em): void
    {
        $trace = new AffecterUser();
        $trace->setDossier($dossier);
        $trace->setExpediteur($this->getUser());
        $trace->setDestinataire($destinataire);
        $trace->setDateAffection(new \DateTime());
        $trace->setMotif(mb_substr($motif, 0, 255));
        $em->persist($trace);
    }
}
