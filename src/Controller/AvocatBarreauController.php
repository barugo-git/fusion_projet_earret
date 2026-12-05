<?php

namespace App\Controller;

use App\Entity\AvocatBarreau;
use App\Form\AvocatBarreauType;
use App\Repository\AvocatBarreauRepository;
use App\Service\ImportAvocats;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

/** Annuaire des avocats du barreau, tenu par l'administrateur. */
#[Route(path: '/admin/avocats')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class AvocatBarreauController extends AbstractController
{
    private const PAR_PAGE = 30;

    #[Route(path: '/', name: 'app_avocat_barreau_index', methods: ['GET'])]
    public function index(Request $request, AvocatBarreauRepository $repository): Response
    {
        $terme = trim((string) $request->query->get('q', ''));
        $page = max(1, $request->query->getInt('page', 1));
        [$avocats, $total] = $repository->rechercher($terme, $page, self::PAR_PAGE);

        return $this->render('avocat_barreau/index.html.twig', [
            'avocats' => $avocats,
            'total' => $total,
            'terme' => $terme,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PAR_PAGE)),
        ]);
    }

    #[Route(path: '/nouveau', name: 'app_avocat_barreau_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $em): Response
    {
        return $this->enregistrer($request, $em, new AvocatBarreau(), 'Avocat ajouté à l\'annuaire.');
    }

    #[Route(path: '/{id}/modifier', name: 'app_avocat_barreau_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, EntityManagerInterface $em, AvocatBarreau $avocat): Response
    {
        return $this->enregistrer($request, $em, $avocat, 'Fiche de l\'avocat mise à jour.');
    }

    #[Route(path: '/{id}/statut', name: 'app_avocat_barreau_statut', methods: ['POST'])]
    public function basculerStatut(Request $request, EntityManagerInterface $em, AvocatBarreau $avocat): Response
    {
        if (!$this->isCsrfTokenValid('statut' . $avocat->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
        $avocat->setActif(!$avocat->isActif())->setUpdatedAt(new \DateTimeImmutable());
        $em->flush();
        // Les flashes sont affichés sans échappement par le gabarit (partials/header) : on échappe ici.
        $this->addFlash('success', htmlspecialchars($avocat->getLibelle()) . ($avocat->isActif()
            ? ' est de nouveau proposé au dépôt des recours.'
            : ' n\'est plus proposé au dépôt des recours.'));

        return $this->redirectToRoute('app_avocat_barreau_index', ['q' => $request->request->get('q')]);
    }

    #[Route(path: '/import', name: 'app_avocat_barreau_import', methods: ['GET', 'POST'])]
    public function import(Request $request, ImportAvocats $import): Response
    {
        $form = $this->createFormBuilder(null, ['csrf_token_id' => 'import_avocats'])
            ->add('fichier', FileType::class, [
                'label' => 'Tableau de l\'Ordre (.xlsx ou .csv)',
                'constraints' => [
                    new NotNull(message: 'Choisissez un fichier.'),
                    // Un CSV enregistré par Excel est souvent détecté en text/plain, un .xlsx en application/zip.
                    new File(maxSize: '5M', extensions: [
                        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
                        'csv' => ['text/csv', 'text/plain', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel'],
                        'txt' => ['text/plain', 'text/csv'],
                    ],
                        extensionsMessage: 'Enregistrez le tableau en .xlsx ou en .csv.'),
                ],
            ])
            ->add('desactiverAbsents', CheckboxType::class, [
                'label' => 'Retirer de la liste les avocats absents du fichier (omis, radiés, décédés)',
                'required' => false,
            ])
            ->add('simulation', CheckboxType::class, [
                'label' => 'Simulation : afficher le résultat sans rien enregistrer',
                'required' => false,
                'data' => true,
            ])
            ->getForm();
        $form->handleRequest($request);

        $rapport = null;
        $colonnes = [];
        if ($form->isSubmitted() && $form->isValid()) {
            $fichier = $form->get('fichier')->getData();
            $simulation = (bool) $form->get('simulation')->getData();
            try {
                $lu = $import->lire($fichier->getPathname(), $fichier->getClientOriginalName());
                $colonnes = $lu['colonnes'];
                $rapport = $import->importer($lu['lignes'], (bool) $form->get('desactiverAbsents')->getData(), $simulation);
                $rapport['simulation'] = $simulation;
                $rapport['lignes'] = count($lu['lignes']);
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->render('avocat_barreau/import.html.twig', [
            'form' => $form->createView(),
            'rapport' => $rapport,
            'colonnes' => $colonnes,
        ]);
    }

    #[Route(path: '/modele.csv', name: 'app_avocat_barreau_modele', methods: ['GET'])]
    public function modele(): Response
    {
        return new Response(ImportAvocats::modeleCsv(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="modele-annuaire-avocats.csv"',
        ]);
    }

    private function enregistrer(Request $request, EntityManagerInterface $em, AvocatBarreau $avocat, string $message): Response
    {
        $form = $this->createForm(AvocatBarreauType::class, $avocat);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($avocat->getId() === null) {
                $em->persist($avocat);
            } else {
                $avocat->setUpdatedAt(new \DateTimeImmutable());
            }
            $em->flush();
            $this->addFlash('success', $message);

            return $this->redirectToRoute('app_avocat_barreau_index', ['q' => $avocat->getNom()]);
        }

        return $this->render('avocat_barreau/form.html.twig', [
            'form' => $form->createView(),
            'avocat' => $avocat,
        ]);
    }
}
