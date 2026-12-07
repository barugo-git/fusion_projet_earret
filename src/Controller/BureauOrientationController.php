<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Entity\Dossier;
use App\Service\MailService;
use App\Form\DossierEditType;
use App\Service\FileUploader;
use App\Service\CodeGenerator;
use App\Form\DossierRequerantType;
use App\Repository\PartieRepository;
use App\Repository\DossierRepository;
use App\Form\DossierRequerantEditType;
use App\Repository\RepresentantRepository;
use App\Repository\ArrondissementRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;

#[IsGranted(new Expression('is_granted("ROLE_GREFFIER") or is_granted("ROLE_GREFFIER_EN_CHEF") or is_granted("ROLE_BUREAU_ORIENTATION")'))]

#[Route(path: '/bureau-orientation')]
class BureauOrientationController extends AbstractController
{
    #[Route(path: '/demandes-en-ligne', name: 'greffier_demande_ligne')]
    public function demandeEnLigne(#[CurrentUser] User    $user, DossierRepository $dossierRepository): Response
    {
        return $this->render('dossier/index.html.twig', [
            'dossiers' => $dossierRepository->findBy(
                [
                    'etatDossier' => 'NOUVEAU',

                    //                'createdBy'=>$this->getUser(),
                    //                'structure'=>$this->getUser()->getStructure()
                ],
                [
                    'dateEnregistrement' => 'DESC',
                ]
            ),
        ]);
    }

    /**
     * Enregistre un recours déposé en ligne. Le bureau d'orientation ne rejette jamais un recours :
     * la validation est la seule suite possible. Envoyée en POST avec un jeton, et seulement
     * pour un recours encore « NOUVEAU » (sinon on remettrait à « RECOURS » un dossier déjà avancé).
     */
    #[Route(path: '/demande/validation/{id}', name: 'greffier_valide_demande', methods: ['POST'])]
    public function validationDemande(Request $request, Dossier $dossier, DossierRepository $dossierRepository, MailService $mailService): Response
    {
        if (!$this->isCsrfTokenValid('valider-demande' . $dossier->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide, recommencez.');

            return $this->redirectToRoute('admin_dossier_details', ['id' => $dossier->getId()], Response::HTTP_SEE_OTHER);
        }
        if ($dossier->getEtatDossier() !== 'NOUVEAU') {
            $this->addFlash('warning', 'Ce recours a déjà été enregistré.');

            return $this->redirectToRoute('admin_dossier_details', ['id' => $dossier->getId()], Response::HTTP_SEE_OTHER);
        }

        $dossier->setCreatedBy($this->getUser());
        $dossier->setEtatDossier('RECOURS');
        $dossierRepository->add($dossier, true);
        $this->addFlash('success', 'Le recours a été enregistré.');
        if ($dossier->getRequerant()->getEmail()) {
            $mail = $dossier->getRequerant()->getEmail();
            $sujet = 'Votre recours a été enregistré';

            $context = [
                'requerent' => $dossier->getRequerant()->getPrenoms() . ' ' . $dossier->getRequerant()->getNom(),
                'codeSuivi' => $dossier->getCodeSuivi(),
                'lien' => $this->generateUrl('front_recours_status', [], UrlGeneratorInterface::ABSOLUTE_URL),

            ];

            $mailService->sendEmail($mail, $sujet, 'notification_valide.html.twig', $context);
        }
        return $this->redirectToRoute('admin_dossier_details', ['id' => $dossier->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route(path: '/editer-requete/{id}', name: 'greffier_demande_edit_recours')]
    public function modifierRecours(
        Dossier $dossier,
        Request $request,
        DossierRepository $dossierRepository,
        FileUploader $fileUploader,
        CodeGenerator $codeGenerator,
        MailService $mailService
    ) {

        $form = $this->createForm(DossierEditType::class, $dossier);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $dossierRepository->add($dossier, true);
            $this->addFlash('success', 'La réquete a été modifiée avec success');
            return $this->redirectToRoute('admin_dossier_details', ['id' => $dossier->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('dossier/new_dossier.html.twig', [
            'dossier' => $dossier,
            'form' => $form,
        ]);
    }


    #[Route(path: '/editer-requerant/{id}', name: 'greffier_demande_edit_requerant')]
    public function modifierRequerant(
        Dossier $dossier,
        Request $request,
        DossierRepository $dossierRepository,
        ArrondissementRepository $arrondissementRepository,
        RepresentantRepository $representantRepository,
        PartieRepository  $requerantRepository
    ) {


        // Le formulaire partait vers le dépôt public (front_requerant) puis vers son étape défendeur.
        $form = $this->createForm(DossierRequerantEditType::class, $dossier);
        // Représentant légal (champ non lié à l'entité) : prérempli avec l'actuel, enregistré à l'envoi.
        $representantActuel = $dossier->getRequerant()?->getRepresentants()->first() ?: null;
        if ($representantActuel) {
            $form->get('requerant')->get('representants1')->setData($representantActuel);
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $localite = $arrondissementRepository->find((int) $request->request->get('localite_requerent'));
            if ($localite) {
                $dossier->getRequerant()->setLocalite($localite);
            }
            $representant = $form->get('requerant')->get('representants1')->getData();
            if ($form->get('requerant')->get('type')->getData() === 'moral' && $representant && ($representant->getNom() || $representant->getPrenom())) {
                $representant->setPartie($dossier->getRequerant());
                $representantRepository->add($representant, false);
            }
            $dossierRepository->add($dossier, true);
            $this->addFlash('success', 'Le requérant a été modifié.');

            return $this->redirectToRoute('admin_dossier_details', ['id' => $dossier->getId()], Response::HTTP_SEE_OTHER);
        }


        return $this->render('dossier/new_dossier_requerant.html.twig', [
            'dossier' => $dossier,
            'form' => $form,
        ]);
    }
}
