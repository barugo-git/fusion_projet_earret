<?php

namespace App\Controller;

use App\Entity\User;
use App\Entity\Dossier;
use App\Entity\Structure;
use App\Entity\AffecterUser;
use App\Entity\AffecterSection;
use App\Form\AffecterUserCRType;
use App\Entity\AffecterStructure;
use App\Form\TransmissionSectionType;
use App\Form\AffecterStructurePGType;
use App\Repository\DossierRepository;
use App\Form\AutorisationOuvertureType;
use App\Repository\StructureRepository;
use App\Repository\UserDossierRepository;
use App\Repository\AffecterUserRepository;
use App\Repository\UserRepository;
use App\Service\Statistiques\Perimetre;
use App\Service\Statistiques\SuiviDesDossiers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Repository\AffecterStructureRepository;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;

/**
 * Présidents des chambres administrative (PCA) et judiciaire (PCJ).
 * Le Président de la Cour suprême (PCS) consulte les listes des deux chambres, sans agir.
 */
#[Route(path: '/president-chambre/dossiers')]
#[IsGranted(new Expression('is_granted("ROLE_PCA") or is_granted("ROLE_PCJ") or is_granted("ROLE_PCS")'))]
class PresidentChambreController extends AbstractController
{
    /** Motif de l'AffecterUser qui enregistre la transmission du dossier à un président de section. */
    public const MOTIF_TRANSMISSION_SECTION = 'TRANSMISSION A LA SECTION';

    #[Route(path: '/liste-recours', name: 'app_president_chambre')]
    public function index(DossierRepository $dossierRepository): Response
    {
        return $this->render('president/recours.html.twig', [
            'dossiers' => $dossierRepository->findBy($this->criteresChambre(['etatDossier' => 'RECOURS'])),
        ]);
    }

    #[Route(path: '/autorisation-dossier/{id}', name: 'autorisation_ouverture_dossier', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_PCA") or is_granted("ROLE_PCJ")'))]
    public function autorisationOvertureDossier(Request $request, Dossier $dossier, DossierRepository $dossierRepository, UserRepository $userRepository): Response
    {
        $this->verifierChambre($dossier);

        $form = $this->createForm(AutorisationOuvertureType::class, $dossier);
        $form->handleRequest($request);
        $greffierEnChef = $userRepository->findOneBy(['titre' => 'GREFFIER EN CHEF', 'actif' => true])?->getFullName();

        if ($form->isSubmitted() && $form->isValid()) {
            $dossier->setEtatDossier("AUTORISATION");
            $dossier->setAutorisation(true);
            $dossierRepository->add($dossier, true);
            $this->addFlash('success', 'L\'autorisation d\'ouverture du recours a été effectuée avec success');

            return $this->redirectToRoute('app_recours_autorisation');
        }

        return $this->render('president/autorisation_ouverture.html.twig', [
            'form' => $form->createView(),
            'greffierEnChef' => $greffierEnChef,
            'dossier' => $dossier,
        ]);
    }

    /**
     * Le dossier ouvert par le greffe revient au président de chambre, qui le transmet à une section
     * en désignant son président, ou le garde. Le président désigné choisit ensuite le greffier et
     * le rapporteur (PresidentSectionController).
     */
    #[Route(path: '/transmission-section/{id}', name: 'pc_transmission_section', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_PCA") or is_granted("ROLE_PCJ")'))]
    public function transmissionSection(Request $request, Dossier $dossier, EntityManagerInterface $em): Response
    {
        $this->verifierChambre($dossier);
        /** @var User $president */
        $president = $this->getUser();

        if ($dossier->getEtatDossier() !== 'OUVERT') {
            $this->addFlash('error', 'Seul un dossier ouvert par le greffe peut être transmis à une section.');
            return $this->redirectToRoute('pc_dossier_ouverture');
        }
        if ($dossier->getAffecterSection()?->getConseillerRapporteur()) {
            $this->addFlash('error', 'Le greffier et le rapporteur de ce dossier sont déjà désignés.');
            return $this->redirectToRoute('pc_dossier_ouverture');
        }

        $form = $this->createForm(TransmissionSectionType::class, null, [
            'chambre' => $president->getStructure(),
            'president_chambre' => $president,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $section = $form->get('section')->getData();
            /** @var User $presidentSection */
            $presidentSection = $form->get('president')->getData();
            $garde = $presidentSection->getId()->equals($president->getId());

            if (!$garde && $presidentSection->getSections() && !$presidentSection->getSections()->getId()->equals($section->getId())) {
                $this->addFlash('error', $presidentSection->getUserInformations() . ' ne préside pas la section « ' . $section->getName() . ' ».');
            } else {
                // Une nouvelle transmission remplace la précédente (le dossier n'a pas encore de rapporteur).
                $affectation = $dossier->getAffecterSection() ?? (new AffecterSection())->setDossier($dossier);
                $affectation->setSection($section);
                $affectation->setDateAffectation(new \DateTime());
                $affectation->setMotif($form->get('annotation')->getData());
                $dossier->setAffecterSection($affectation);

                $transmission = (new AffecterUser())
                    ->setDossier($dossier)
                    ->setExpediteur($president)
                    ->setDestinataire($presidentSection)
                    ->setDateAffection(new \DateTime())
                    ->setMotif(self::MOTIF_TRANSMISSION_SECTION);

                $em->persist($affectation);
                $em->persist($transmission);
                $em->flush();

                if ($garde) {
                    $this->addFlash('success', 'Vous gardez le dossier : désignez maintenant le greffier et le rapporteur.');
                    return $this->redirectToRoute('ps_affectation', ['id' => $dossier->getId()]);
                }

                $this->addFlash('success', 'Le dossier a été transmis à ' . $presidentSection->getUserInformations() . ' (' . $section->getName() . ').');
                return $this->redirectToRoute('pc_dossier_ouverture');
            }
        }

        return $this->render('president/transmission_section.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/liste-recours-autorisation', name: 'app_recours_autorisation')]
    public function listeRecoursAutorise(DossierRepository $dossierRepository): Response
    {
        return $this->render('president/liste-autorisation.html.twig', [
            'dossiers' => $dossierRepository->findBy($this->criteresChambre(['etatDossier' => 'AUTORISATION'])),
        ]);
    }

    #[Route(path: '/dossiers-ouverts', name: 'pc_dossier_ouverture', methods: ['GET', 'POST'])]
    public function ListeAffectations(DossierRepository $dossierRepository): Response
    {
        return $this->render('dossier/dossier_ouvert_pc.html.twig', [
            'dossiers' => $dossierRepository->findBy($this->criteresChambre(['etatDossier' => 'OUVERT'])),
            'motif_transmission' => self::MOTIF_TRANSMISSION_SECTION,
        ]);
    }

    #[Route(path: '/conclusions-parquets', name: 'pc_conclusion_parquet', methods: ['GET', 'POST'])]
    public function conclusionDuParquet(DossierRepository $dossierRepository): Response
    {
        return $this->render('president/conclusion_parquet.html.twig', [
            'dossiers' => $dossierRepository->findBy($this->criteresChambre(['etatDossier' => 'CONCLUSION DISPONIBLE'])),
        ]);
    }

    #[Route(path: '/affectations-au-parquet/', name: 'pc_dossier_affectations_list')]
    public function affectationsPG(DossierRepository $dossierRepository): Response
    {
        return $this->render('president/liste_affectation_PG.html.twig', [
            'dossiers' => $dossierRepository->findBy($this->criteresChambre(['statut' => 'Dossier audiencé'])),
        ]);
    }

    #[Route(path: '/affectation-au-parquet/dossier/{id}', name: 'pc_affecter_dossier_au_pg', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_PCA") or is_granted("ROLE_PCJ")'))]
    public function affectionStructureDossier(#[CurrentUser] User $user, Request $request, AffecterStructureRepository $affecterStructureRepository, Dossier $dossier, StructureRepository $structureRepository): Response
    {
        $this->verifierChambre($dossier);

        $affecterStructure = new AffecterStructure();
        $affecterStructure->setDossier($dossier);
        $form = $this->createForm(AffecterStructurePGType::class, $affecterStructure);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $pg = $structureRepository->findOneBy([
                'codeStructure' => 'PG'
            ]);
            $affecterStructure->setStructure($pg);
            $affecterStructure->setDe($user->getStructure());
            $affecterStructureRepository->add($affecterStructure, true);
            $this->addFlash('success', 'le dossier a été bien affecté au parquet');

            return $this->redirectToRoute('pc_dossier_affectations_list');
        }

        return $this->render('president/affectationPCauPG.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/transfert-dossier-au-conseiller-rapporteur/{id}', name: 'pc_transfert_rapporteur', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression('is_granted("ROLE_PCA") or is_granted("ROLE_PCJ")'))]
    public function affectionUser(Request $request, UserDossierRepository $userDossierRepository, AffecterUserRepository $affecterUserRepository, Dossier $dossier): Response
    {
        $this->verifierChambre($dossier);

        $affecterUser = new AffecterUser();
        $affecterUser->setDossier($dossier);
        $form = $this->createForm(AffecterUserCRType::class, $affecterUser);
        $form->handleRequest($request);
        $destinataire = $userDossierRepository->findOneBy([
            'dossier' => $dossier,
            'profil' => 'CONSEILLER RAPPORTEUR'
        ]);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$destinataire) {
                $this->addFlash('error', 'Aucun conseiller rapporteur n\'est désigné pour ce dossier.');
                return $this->redirectToRoute('admin_dossier_affections', ['id' => $dossier->getId()]);
            }
            $dossier->setEtatDossier('AVIS CR');
            $affecterUser->setExpediteur($this->getUser());
            $affecterUser->setDestinataire($destinataire->getUser());
            $affecterUserRepository->add($affecterUser, true);

            $this->addFlash('success', 'Le dossier a été bien transféré au conseiller rapporteur.');
            return $this->redirectToRoute('admin_dossier_affections', ['id' => $dossier->getId()]);
        }

        return $this->render('president/affectation_conseiller_rapporteut.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    /**
     * Le président d'une chambre ne voit que les dossiers de sa chambre ; le PCS voit les deux.
     */
    private function criteresChambre(array $criteres): array
    {
        if ($this->estPresidentDeLaCour()) {
            return $criteres;
        }

        return $criteres + ['structure' => $this->chambreDuPresident()];
    }

    /**
     * Suivi des dossiers en cours : étape de chaque dossier, depuis quand, et échéance du manuel.
     * Président de chambre : les dossiers de sa chambre ; Président de la Cour : toute la Cour. Consultation seule.
     */
    #[Route(path: '/suivi', name: 'pc_suivi_dossiers', methods: ['GET'])]
    public function suivi(Request $request, #[CurrentUser] User $user, SuiviDesDossiers $suivi): Response
    {
        $perimetre = Perimetre::pour($user);
        if (!$perimetre || !in_array($perimetre->type, [Perimetre::CHAMBRE, Perimetre::COUR], true)) {
            $this->addFlash('warning', 'Votre compte n\'est rattaché à aucune chambre : le suivi des dossiers n\'est pas disponible.');

            return $this->redirectToRoute('app_index');
        }

        $filtres = [
            'chambre' => $perimetre->type === Perimetre::COUR ? trim((string) $request->query->get('chambre', '')) : '',
            'section' => trim((string) $request->query->get('section', '')),
            'rapporteur' => trim((string) $request->query->get('rapporteur', '')),
            'etape' => array_key_exists($etape = (string) $request->query->get('etape', ''), SuiviDesDossiers::ETAPES) ? $etape : '',
            'retard' => $request->query->getBoolean('retard'),
        ];

        return $this->render('president/suivi.html.twig', [
            'perimetre' => $perimetre,
            'suivi' => $suivi->suivre($perimetre, $filtres),
            'filtres' => $filtres,
            'etapes' => SuiviDesDossiers::ETAPES,
        ]);
    }

    /**
     * Un président de chambre n'agit que sur les dossiers de sa chambre.
     */
    private function verifierChambre(Dossier $dossier): void
    {
        $chambre = $this->chambreDuPresident();
        if (!$dossier->getStructure() || !$dossier->getStructure()->getId()->equals($chambre->getId())) {
            throw $this->createAccessDeniedException('Ce dossier ne relève pas de votre chambre.');
        }
    }

    private function estPresidentDeLaCour(): bool
    {
        return $this->isGranted('ROLE_PCS') && !$this->isGranted('ROLE_PCA') && !$this->isGranted('ROLE_PCJ');
    }

    private function chambreDuPresident(): Structure
    {
        /** @var User $user */
        $user = $this->getUser();
        $chambre = $user->getStructure();
        if (!$chambre) {
            throw $this->createAccessDeniedException('Votre compte n\'est rattaché à aucune chambre.');
        }

        return $chambre;
    }
}
