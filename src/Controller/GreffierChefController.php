<?php

namespace App\Controller;

use App\Entity\Dossier;
use App\Entity\UserDossier;
use App\Form\UserDossierType;
use App\Entity\AffecterStructure;
use App\Form\AffectationUserType;
use App\Form\AffecterStructureType;
use App\Repository\PartieRepository;
use App\Repository\DossierRepository;
use App\Repository\DefendeurRepository;
use App\Repository\UserDossierRepository;
use App\Repository\ArrondissementRepository;
use App\Repository\AffecterSectionRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Repository\AffecterStructureRepository;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;

#[Route(path: '/greffier-en-chef')]
#[IsGranted('ROLE_GREFFIER_EN_CHEF')]
class GreffierChefController extends AbstractController
{
    #[Route(path: '/', name: 'greffier_chef_recours')]
    public function index(DossierRepository $dossierRepository): Response
    {
        $listRecours = $dossierRepository->findBy([
            'autorisation'=>true,
            'etatDossier'=>'AUTORISATION'
        ]);
        return $this->render('greffe/liste-autorisation-greffe-chef.html.twig',
            [
                'dossiers' => $listRecours,
            ]);
    }

    #[Route(path: '/affecter-un-greffe/{id}', name: 'greffier_chef_affectations_greffe')]
    public function affecteUnGreffe(Request $request, Dossier $dossier, UserDossierRepository $userDossierRepository, DossierRepository $dossierRepository)
    {
        $affectation = new UserDossier();
        $form = $this->createForm(AffectationUserType::class, $affectation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $dossier->setEtatDossier("AFFECTE");
            $dossierRepository->add($dossier);

            $affectation->setDossier($dossier);
            $affectation->setProfil('GREFFE');
            $affectation->setNature('AFFECTATION');
            $userDossierRepository->add($affectation, true);

            $this->addFlash('success', 'le recours a été bien affecté au greffier');
            return $this->redirectToRoute('greffier_chef_affectations_greffe_list');
        }

        return $this->render('greffe/new_affectation_greffe.html.twig', [
            'dossier' => $dossier,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/liste-affectation-greffier', name: 'greffier_chef_affectations_greffe_list')]
    public function listeAfectationGreffier(DossierRepository $dossierRepository): \Symfony\Component\HttpFoundation\Response
    {
        $listeAffectation = $dossierRepository->listeGreffierRecours();
        return $this->render('greffe/liste-greffe-recours.html.twig',
            [
                'dossiers' => $listeAffectation,
            ]);
    }

    #[Route(path: '/liste-dossier-ouvert', name: 'greffier_chef_dossier_affectations_list')]
    public function ListeAffectations(DossierRepository $dossierRepository): \Symfony\Component\HttpFoundation\Response
    {

        return $this->render('dossier/index_affectation.html.twig', [
            'dossiers' => $dossierRepository->findBy(['etatDossier' => 'OUVERT']),
        ]);
    }
    #[Route(path: '/affectation/structure/{id}', name: 'greffier_chef_affectation_structure_new', methods: ['GET', 'POST'])]
    public function affectionStructureDossier(Request $request, AffecterStructureRepository $affecterStructureRepository, Dossier $dossier): Response
    {
        $affecterStructure = new AffecterStructure();
        $affecterStructure->setDossier($dossier);
        $form = $this->createForm(AffecterStructureType::class, $affecterStructure);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $affecterStructure->setDe($this->getUser()->getStructure());
            $affecterStructureRepository->add($affecterStructure, true);
            $this->addFlash('success', 'le dossier a été bien affecté à la structure : ' . $form->get('structure')->getData()->getName());

            return $this->redirectToRoute('admin_dossier_affections', ['id' => $dossier->getId()]);
        }

        return $this->render('affecter_structure/new.html.twig', [
//            'affecter_structure' => $affecterStructure,
            'dossier' => $dossier,
            'form' => $form,
        ]);
    }

    #[Route(path: '/requete-speciale', name: 'greffier_chef__requete_speciale_new')]
    // L'ancienne « requête spéciale » (formulaire d'un seul écran, jamais enregistrable : structure forcée à 1,
    // identifiants de champs erronés) est remplacée par la saisie d'un recours en étapes.
    public function new(): Response
    {
        return $this->redirectToRoute('app_dossier_new_requerant');
    }

    #[Route(path: '/pouvoir-cassation', name: 'greffier_chef_pouvoir_cassation_new')]
    // Copie de l'ancienne « requête spéciale » (même formulaire, jamais enregistrable) : saisie en étapes.
    public function pouvoirCassation(): Response
    {
        return $this->redirectToRoute('app_dossier_new_requerant');
    }
}
