<?php

namespace App\Controller;

use App\Repository\DossierRepository;
use App\Security\AccesPartie;
use App\Service\FichiersTeleverses;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Téléchargement des fichiers téléversés, rangés hors du dossier public (voir FichiersTeleverses).
 *
 * Accès :
 *  - tout compte connecté (tous les comptes de la plateforme sont ceux du personnel de la Cour) ;
 *  - une partie, sans compte, pour les fichiers de sa page de suivi, une fois le dossier ouvert avec son code ;
 *  - un lien signé et daté, envoyé par courriel (notification de l'arrêt).
 * Sinon, le visiteur est renvoyé vers la page de suivi, sans apprendre si le fichier existe.
 */
class FichierController extends AbstractController
{
    /** Types affichés dans le navigateur ; tout autre fichier est proposé au téléchargement, jamais interprété. */
    private const AFFICHABLES = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    #[Route(path: '/fichiers/{nom}', name: 'fichier', requirements: ['nom' => '[^/\\\\]+'], methods: ['GET'])]
    public function telecharger(
        string $nom,
        Request $request,
        FichiersTeleverses $fichiers,
        AccesPartie $accesPartie,
        DossierRepository $dossiers,
        UriSigner $signataire,
    ): Response {
        $nom = FichiersTeleverses::nom($nom);
        $autorise = $nom !== null && (
            $this->getUser() !== null
            || $signataire->checkRequest($request)
            || $this->ouvertParUnePartie($nom, $accesPartie, $dossiers)
        );
        if (!$autorise) {
            $this->addFlash('warning', 'Ce document s\'ouvre depuis votre page de suivi, après saisie de votre code de suivi. Le personnel de la Cour doit être connecté.');

            return $this->redirectToRoute('front_recours_status');
        }

        $chemin = $fichiers->chemin($nom);
        if ($chemin === null) {
            throw $this->createNotFoundException('Ce document est introuvable.');
        }

        $reponse = new BinaryFileResponse($chemin);
        $type = $reponse->getFile()->getMimeType();
        $reponse->setContentDisposition(
            in_array($type, self::AFFICHABLES, true) ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $nom,
            preg_replace('/[^\x20-\x7E]|[\/\\\\%"]/', '_', $nom),
        );
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->setPrivate();
        $reponse->headers->addCacheControlDirective('no-store');

        return $reponse;
    }

    private function ouvertParUnePartie(string $nom, AccesPartie $accesPartie, DossierRepository $dossiers): bool
    {
        foreach ($accesPartie->dossiersOuverts() as $id) {
            $dossier = $dossiers->find($id);
            if ($dossier && in_array($nom, FichiersTeleverses::visiblesParLesParties($dossier), true)) {
                return true;
            }
        }

        return false;
    }
}
