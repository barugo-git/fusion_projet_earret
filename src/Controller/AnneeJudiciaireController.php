<?php

namespace App\Controller;

use App\Entity\AnneeJudiciaire;
use App\Form\AnneeJudiciaireType;
use App\Repository\AnneeJudiciaireRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Dates de rentrée solennelle : elles découpent les statistiques en années judiciaires. */
#[Route(path: '/parametres/annees-judiciaires')]
#[IsGranted(new Expression('is_granted("ROLE_SUPER_ADMIN") or is_granted("ROLE_GREFFIER_EN_CHEF")'))]
class AnneeJudiciaireController extends AbstractController
{
    #[Route(path: '', name: 'annee_judiciaire_index', methods: ['GET', 'POST'])]
    public function index(Request $request, AnneeJudiciaireRepository $annees, EntityManagerInterface $em): Response
    {
        $annee = new AnneeJudiciaire();
        $form = $this->createForm(AnneeJudiciaireType::class, $annee);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($annee);
            $em->flush();
            $this->addFlash('success', 'Année judiciaire ' . $annee->getLibelle() . ' enregistrée.');

            return $this->redirectToRoute('annee_judiciaire_index');
        }

        return $this->render('annee_judiciaire/index.html.twig', [
            'annees' => $annees->toutes(),
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route(path: '/{id}/modifier', name: 'annee_judiciaire_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, AnneeJudiciaire $annee, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(AnneeJudiciaireType::class, $annee);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            $this->addFlash('success', 'Année judiciaire ' . $annee->getLibelle() . ' modifiée.');

            return $this->redirectToRoute('annee_judiciaire_index');
        }

        return $this->render('annee_judiciaire/edit.html.twig', ['annee' => $annee, 'form' => $form]);
    }

    #[Route(path: '/{id}/supprimer', name: 'annee_judiciaire_delete', methods: ['POST'])]
    public function delete(Request $request, AnneeJudiciaire $annee, EntityManagerInterface $em): Response
    {
        if ($this->isCsrfTokenValid('supprimer-annee-' . $annee->getId(), (string) $request->request->get('_token'))) {
            $em->remove($annee);
            $em->flush();
            $this->addFlash('success', 'Année judiciaire ' . $annee->getLibelle() . ' supprimée.');
        }

        return $this->redirectToRoute('annee_judiciaire_index');
    }
}
