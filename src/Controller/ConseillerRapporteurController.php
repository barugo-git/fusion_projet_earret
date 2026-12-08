<?php

namespace App\Controller;

use App\Entity\Dossier;
use App\Entity\Mouvement;
use App\Entity\AffecterUser;
use App\Entity\Instructions;
use App\Service\MailService;
use App\Service\MesuresDesParties;
use App\Service\FileUploader;
use App\Form\ReponseMesureType;
use App\Repository\UserRepository;
use App\Entity\MesuresInstructions;
use App\Repository\RenvoiInstructionRepository;
use App\Repository\StatutRepository;
use App\Form\MesuresInstructionsType;
use App\Repository\DossierRepository;
use App\Repository\MouvementRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\Repository\UserDossierRepository;
use App\Entity\ReponseMesuresInstructions;
use App\Repository\InstructionsRepository;
use App\Form\RapportConseillerRapporteurType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use App\Repository\MesuresInstructionsRepository;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;

#[Route(path: '/conseiller-rapporteur')]
#[IsGranted('ROLE_CONSEILLER')]
class ConseillerRapporteurController extends AbstractController
{
    private const LIBELLE_COMMUNICATION_CONCLUSIONS = Instructions::COMMUNICATION_CONCLUSIONS;
    private const DELAI_OBSERVATIONS_CONCLUSIONS = 30;

    public function __construct(private readonly MesuresDesParties $mesuresDesParties)
    {
    }

    #[Route(path: '/', name: 'app_conseiller_rapporteur')]
    public function index(DossierRepository $dossierRepository, RenvoiInstructionRepository $renvoiRepository): Response
    {
        $dossiers = $dossierRepository->listeDossierOuvertParConseillerRapporteur($this->getUser());
        $renvois = $renvoiRepository->enCoursParDossier($dossiers);
        // Dossier renvoyé : remise au rôle possible quand la communication de la pièce est ordonnée et exécutée.
        $remiseAuRolePossible = [];
        foreach ($renvois as $id => $renvoi) {
            $dossier = $renvoi->getDossier();
            $remiseAuRolePossible[$id] = RenvoiInstructionController::mesuresDepuis($dossier, $renvoi) !== [] && $dossier->getMesuresNonTerminees() === [];
        }

        return $this->render('conseiller_rapporteur/cr_index_ouverture.html.twig', [
            'dossiers' => $dossiers,
            'renvois' => $renvois,
            'remiseAuRolePossible' => $remiseAuRolePossible,
        ]);
    }

    #[Route(path: '/mesures-instructions', name: 'app_conseiller_rapporteur_liste_mesures_instructions')]
    public function listeMesuresInstructions(MesuresInstructionsRepository $mesuresInstructionsRepository): Response
    {
        return $this->render('conseiller_rapporteur/liste_mesure_instruction.html.twig', [
            'mesures' => $mesuresInstructionsRepository->findBy(['conseillerRapporteur' => $this->getUser()]),
        ]);
    }

    #[Route(path: '/nouvelle-mesure-instruction/dossier/{id}', name: 'app_conseiller_rapporteur_nouvelle_mesure_instruction')]
    public function mesuresInstruction(
        Request $request,
        Dossier $dossier,
        EntityManagerInterface $entityManager,
        UserDossierRepository $userDossierRepository,
        InstructionsRepository $instructionsRepository,
        MesuresInstructionsRepository $mesuresInstructionsRepository,
        MailService $mailService

    ): Response {
        $this->verifierRapporteur($dossier, $userDossierRepository);
        if ($dossier->isFinMesuresInstruction()) {
            $this->addFlash('error', 'L\'instruction de ce dossier est close : plus aucune mesure d\'instruction ne peut être prescrite.');
            return $this->redirectToRoute('app_conseiller_rapporteur');
        }

        $mesureInstruction = new MesuresInstructions();
        $form = $this->createForm(MesuresInstructionsType::class, $mesureInstruction);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            $nouvelleInstructionLibelle = $request->request->get('nouvelle_instruction');
            $nouvelleInstructionDelai = $request->request->get('delai_nouvelle_instruction');

            $idgreffier = $userDossierRepository->findOneBy([
                'dossier' => $dossier,
                'profil' => 'GREFFIER'
            ]);
            if (!$idgreffier) {
                $this->addFlash('error', 'Aucun greffier n\'est affecté à ce dossier.');
                return $this->redirectToRoute('app_conseiller_rapporteur');
            }

            if (!empty($nouvelleInstructionLibelle) && !empty($nouvelleInstructionDelai)) {
                $instruction = new Instructions();
                $instruction->setLibelle($nouvelleInstructionLibelle);
                $instruction->setDelais((int)$nouvelleInstructionDelai);
                $instruction->setActive(true);

                $entityManager->persist($instruction);
                $entityManager->flush();

                $mesureInstruction->setInstruction($instruction);
            } else {
                $instruction = $form->get('instruction')->getData();
                if (!$instruction) {
                    $this->addFlash('error', 'Aucune instruction sélectionnée ou créée');
                    return $this->render('conseiller_rapporteur/new_mesures_instructins.html.twig', [
                        'dossier' => $dossier,
                        'form' => $form->createView(),
                    ]);
                }
                $mesureInstruction->setInstruction($instruction);
            }

            $mesureInstruction->setGreffier($idgreffier->getUser());
            $mesureInstruction->setDossier($dossier);
            $mesureInstruction->setCreatedAt(new \DateTime());
            // Échéance selon l'unité de l'instruction (jours, ou mois du calendrier).
            $mesureInstruction->setTermineAt($instruction->echeance($mesureInstruction->getCreatedAt()));
            if ($this->isGranted('ROLE_CONSEILLER')) {
                $mesureInstruction->setConseillerRapporteur($this->getUser());
            }

            $partiesConcernes = $form->get('partiesConcernes')->getData();
            $mesureInstruction->setPartiesConcernes($partiesConcernes);

            $observations = $form->get('observations')->getData();
            if ($observations) {
                $mesureInstruction->setObservations($observations);
            }
            $mesureInstruction->setEtat('EN COURS');
            $entityManager->persist($mesureInstruction);
            $entityManager->flush();

            $this->addFlash('success', 'La mesure d\'instruction a été créée avec succès.');

            $greffier = null;

            foreach ($dossier->getUserDossiers() as $userDossier) {
                if ($userDossier->getProfil() === 'GREFFIER') {
                    $greffier = $userDossier->getUser();
                    break;
                }
            }

            if ($greffier) {
                $nomGreffier = $greffier->getUserInformations(); // ou getFullName() selon ton entité User
            } else {
                $nomGreffier = 'Aucun greffier affecté';
            }

            $mail = $greffier->getUserIdentifier();
            $sujet = 'Nouvelle Mesure d\'instruction';

            $context = [
                'greffier' => $nomGreffier,
                'numeroRecours' => $dossier->getReferenceDossier() ?? $dossier->getCodeSuivi(),
                'mesureInstruction' => $mesureInstruction->getInstruction()->getLibelle(),
                'lien' => $this->generateUrl('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL)

            ];

            $mailService->sendEmail($mail, $sujet, 'mail_new_instruction.html.twig', $context);

            return $this->redirectToRoute('greffier_mesures_instructions_dossier_list', ['id' => $dossier->getId()]);
        }



        return $this->render('conseiller_rapporteur/new_mesures_instructins.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/reposnse-mesures-instruction/instruction/{id}', name: 'app_conseiller_rapporteur_mesures_instructions_reponse')]
    public function reponseMesuresInstruction(Request $request, MesuresInstructions $mesuresInstructions): Response
    {
        $reponse = new ReponseMesuresInstructions();
        $form = $this->createForm(ReponseMesureType::class, $reponse);
        $form->handleRequest($request);

        return $this->render('conseiller_rapporteur/reponses_mesures_instructins.html.twig', [
            'mesures' => $mesuresInstructions,
            'form' => $form->createView(),
        ]);
    }

    /**
     * Dépôt du rapport du conseiller rapporteur (manuel, partie IV).
     * - Chambre administrative (4.2) : le rapport clôt l'instruction, avant les conclusions du Parquet général.
     * - Procédure judiciaire (4.3 et 4.4.1) : l'instruction est d'abord close sans rapport (cloture-instruction) ;
     *   le rapport final vient après les conclusions du Parquet général et leur communication aux parties.
     */
    #[Route(path: '/rapport-mesures-instructions/{id}', name: 'app_conseiller_rapporteur_rapport')]
    public function rapportConseillerRapporteur(Request $request, Dossier $dossier, UserRepository $userRepository, StatutRepository $statutRepository, EntityManagerInterface $em, FileUploader $fileUploader, UserDossierRepository $userDossierRepository): Response
    {
        $this->verifierRapporteur($dossier, $userDossierRepository);
        $procedureJudiciaire = $dossier->suitProcedureJudiciaire();

        $refus = match (true) {
            $dossier->getRapportCR() !== null => 'Le rapport de ce dossier a déjà été déposé.',
            $procedureJudiciaire && !$dossier->isFinMesuresInstruction() => 'Dans cette procédure, clôturez d\'abord l\'instruction : le rapport final se dépose après les conclusions du Parquet général et leur communication aux parties.',
            $procedureJudiciaire && !$dossier->isCommunicationConclusionsFaite() => 'Le rapport final se dépose une fois les conclusions du Parquet général communiquées aux parties par le greffe.',
            // Manuel 4.3 : « 48 h et 30 jours » — le rapport final attend les observations des deux parties ou la fin du délai.
            $procedureJudiciaire && !$dossier->isObservationsCloses() => 'Le rapport final se dépose après les observations des deux parties, ou à l\'expiration de leur délai le '
                . $dossier->getDateLimiteObservations()?->format('d/m/Y') . '.',
            !$procedureJudiciaire && $dossier->isFinMesuresInstruction() => 'L\'instruction de ce dossier est déjà close.',
            !$procedureJudiciaire && $dossier->getMesuresNonTerminees() !== [] => $this->messageMesuresNonTerminees($dossier),
            default => null,
        };
        if ($refus) {
            $this->addFlash('error', $refus);
            return $this->redirectToRoute($procedureJudiciaire && $dossier->isFinMesuresInstruction() ? 'cr_conclusion_parquet' : 'app_conseiller_rapporteur');
        }

        $form = $this->createForm(RapportConseillerRapporteurType::class, $dossier);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $document = $form->get('document')->getData();
            if (!$document) {
                $this->addFlash('error', 'Joignez le rapport signé.');
            } else {
                $dossier->setRapportCR($fileUploader->upload($document, $dossier->getReferenceDossier(), 'piecesJointes'));

                if ($procedureJudiciaire) {
                    $this->signalerAuPresidentDeChambre($dossier, 'Rapport final', $userRepository, $em);
                } else {
                    $this->cloreInstruction($dossier, "Rapport de fin d'instruction", $statutRepository, $userDossierRepository, $userRepository, $em);
                }
                $em->flush();

                $this->addFlash('success', $procedureJudiciaire
                    ? 'Le rapport final a été déposé : le dossier peut être mis au rôle.'
                    : 'Le rapport a été déposé et l\'instruction est close.');

                return $this->redirectToRoute($procedureJudiciaire ? 'cr_conclusion_parquet' : 'app_conseiller_rapporteur');
            }
        }

        return $this->render('conseiller_rapporteur/productionRapport.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    /**
     * Procédure judiciaire : le rapporteur déclare le dossier en état, ce qui le rend transmissible
     * au Parquet général par le président de chambre. Le rapport final viendra plus tard.
     */
    #[Route(path: '/cloture-instruction/{id}', name: 'cr_cloture_instruction', methods: ['POST'])]
    public function clotureInstruction(Request $request, Dossier $dossier, UserRepository $userRepository, StatutRepository $statutRepository, EntityManagerInterface $em, UserDossierRepository $userDossierRepository, RenvoiInstructionRepository $renvoiRepository): Response
    {
        $this->verifierRapporteur($dossier, $userDossierRepository);

        $refus = match (true) {
            !$this->isCsrfTokenValid('cloture' . $dossier->getId(), (string) $request->request->get('_token')) => 'Jeton de sécurité invalide, recommencez.',
            $renvoiRepository->enCours($dossier) !== null => 'Ce dossier a été renvoyé à l\'instruction par la formation : une fois la pièce communiquée, remettez-le au rôle.',
            !$dossier->suitProcedureJudiciaire() => 'Dans cette procédure, l\'instruction se clôt par le dépôt du rapport.',
            (bool) $dossier->isFinMesuresInstruction() => 'L\'instruction de ce dossier est déjà close.',
            $dossier->getMesuresNonTerminees() !== [] => $this->messageMesuresNonTerminees($dossier),
            default => null,
        };
        if ($refus) {
            $this->addFlash('error', $refus);
            return $this->redirectToRoute('app_conseiller_rapporteur');
        }

        $this->cloreInstruction($dossier, 'Fin d\'instruction : dossier en état', $statutRepository, $userDossierRepository, $userRepository, $em);
        $em->flush();

        $this->addFlash('success', 'L\'instruction est close. Le président de chambre peut transmettre le dossier au Parquet général ; vous déposerez le rapport final après la communication de ses conclusions aux parties.');

        return $this->redirectToRoute('app_conseiller_rapporteur');
    }

    private function cloreInstruction(Dossier $dossier, string $motif, StatutRepository $statutRepository, UserDossierRepository $userDossierRepository, UserRepository $userRepository, EntityManagerInterface $em): void
    {
        // Le défendeur qui n'a pas produit son mémoire en défense dans le délai est forclos.
        $this->mesuresDesParties->forclore($dossier);
        $dossier->setFinMesuresInstruction(true);
        $dossier->setFinMesuresInstructionAt(new \DateTime());
        // Avant : le statut était cherché sous le seul libellé « Dossier audiencé » et la page plantait
        // (erreur 500) quand la table statut l'écrivait autrement (« Dossiers audiencé »).
        $dossier->setStatut(Dossier::STATUT_INSTRUCTION_CLOSE);

        $mouvement = new Mouvement();
        $mouvement->setDateMouvement(new \DateTime());
        $mouvement->setDossier($dossier);
        $mouvement->setStatut($statutRepository->findOneBy(['libelle' => [Dossier::STATUT_INSTRUCTION_CLOSE, 'Dossiers audiencé']]));
        $mouvement->setUser($userDossierRepository->findOneBy(['dossier' => $dossier, 'profil' => ['GREFFIER', 'GREFFIER EN CHEF']])?->getUser());
        $em->persist($mouvement);

        $this->signalerAuPresidentDeChambre($dossier, $motif, $userRepository, $em);
    }

    private function signalerAuPresidentDeChambre(Dossier $dossier, string $motif, UserRepository $userRepository, EntityManagerInterface $em): void
    {
        $affectation = new AffecterUser();
        $affectation->setDossier($dossier);
        $affectation->setExpediteur($this->getUser());
        $affectation->setDestinataire($userRepository->findOneBy(['structure' => $dossier->getStructure(), 'titre' => ['PRESIDENT DE STRUCTURE'], 'actif' => true]));
        $affectation->setDateAffection(new \DateTime());
        $affectation->setMotif($motif);
        $em->persist($affectation);
    }

    /** Seul le conseiller rapporteur désigné sur le dossier agit sur son instruction. */
    private function verifierRapporteur(Dossier $dossier, UserDossierRepository $userDossierRepository): void
    {
        if (!$userDossierRepository->findOneBy(['dossier' => $dossier, 'user' => $this->getUser(), 'profil' => 'CONSEILLER RAPPORTEUR'])) {
            throw $this->createAccessDeniedException('Vous n\'êtes pas le rapporteur de ce dossier.');
        }
    }

    private function messageMesuresNonTerminees(Dossier $dossier): string
    {
        $libelles = array_map(fn (MesuresInstructions $m) => ($m->getInstruction()?->getLibelle() ?? 'mesure sans libellé')
            . ($m->getTermineAt() ? ' (délai jusqu\'au ' . $m->getTermineAt()->format('d/m/Y') . ')' : ''), $dossier->getMesuresNonTerminees());

        return 'Le dossier n\'est pas en état : le greffe n\'a pas terminé ces mesures d\'instruction : ' . implode(', ', $libelles) . '.';
    }

    #[Route(path: '/conclusions-parquets', name: 'cr_conclusion_parquet', methods: ['GET', 'POST'])]
    public function conclusionDuParquet(DossierRepository $dossierRepository): Response
    {
        $conclusion = $dossierRepository->listeConclusionPGParConseillerRapporteur($this->getUser());
        return $this->render('conseiller_rapporteur/conclusion_parquet.html.twig', [
            'dossiers' => $conclusion
        ]);
    }

    #[Route(path: '/nouvelle-mesure-instruction-avis-parties/dossier/{id}', name: 'cr_mesure_instruction_avis_partie')]
    public function mesuresInstructionConclusion(UserDossierRepository $userDossierRepository, MesuresInstructionsRepository $mesuresInstructionsRepository, InstructionsRepository $instructionsRepository, EntityManagerInterface $entityManager, Request $request, Dossier $dossier): Response
    {
        // Manuel de procédures, 4.3 : le rapporteur fait communiquer les conclusions du Parquet général
        // aux parties, qui ont 30 jours pour présenter leurs observations.
        // Avant : setInstruction() recevait un texte et setDelais() n'existe pas, la page plantait.
        $this->verifierRapporteur($dossier, $userDossierRepository);
        if ($dossier->hasCommunicationConclusions()) {
            $this->addFlash('error', 'La communication des conclusions aux parties a déjà été demandée au greffe.');
            return $this->redirectToRoute('greffier_mesures_instructions_dossier_list', ['id' => $dossier->getId()]);
        }

        $instruction = $instructionsRepository->findOneBy(['libelle' => self::LIBELLE_COMMUNICATION_CONCLUSIONS]);
        if (!$instruction) {
            $instruction = new Instructions();
            $instruction->setLibelle(self::LIBELLE_COMMUNICATION_CONCLUSIONS);
            $instruction->setDelais(self::DELAI_OBSERVATIONS_CONCLUSIONS);
            $instruction->setActive(true);
            // Enregistrée tout de suite pour figurer, présélectionnée, dans la liste du formulaire.
            $entityManager->persist($instruction);
            $entityManager->flush();
        }

        $mesure = new MesuresInstructions();
        $mesure->setInstruction($instruction);
        $mesure->setPartiesConcernes('Aux deux parties');

        $form = $this->createForm(MesuresInstructionsType::class, $mesure);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $greffier = $userDossierRepository->findOneBy([
                'dossier' => $dossier,
                'profil' => 'GREFFIER'
            ]);
            if (!$greffier) {
                $this->addFlash('error', 'Aucun greffier n\'est affecté à ce dossier.');
                return $this->redirectToRoute('greffier_mesures_instructions_dossier_list', ['id' => $dossier->getId()]);
            }

            // Le rapporteur peut choisir une autre instruction ; sans choix, on garde la communication des conclusions.
            if (!$mesure->getInstruction()) {
                $mesure->setInstruction($instruction);
            }

            $mesure->setNature(Dossier::NATURE_COMMUNICATION_CONCLUSIONS);
            $mesure->setGreffier($greffier->getUser());
            $mesure->setDossier($dossier);
            $mesure->setConseillerRapporteur($this->getUser());
            $mesure->setCreatedAt(new \DateTime());
            $mesure->setTermineAt($mesure->getInstruction()->getDelais() !== null
                ? $mesure->getInstruction()->echeance(new \DateTime())
                : (new \DateTime())->modify('+' . self::DELAI_OBSERVATIONS_CONCLUSIONS . ' days'));
            $mesure->setEtat('EN COURS');

            $dossier->setEtatDossier('AVIS GREFFE');

            $mesuresInstructionsRepository->add($mesure, true);

            return $this->redirectToRoute('greffier_mesures_instructions_dossier_list', ['id' => $dossier->getId()]);
        }

        return $this->render('conseiller_rapporteur/new_mesures_instructins.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }
}
