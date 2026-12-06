<?php

namespace App\Controller;

use App\Repository\ActeRepository;
use App\Service\Actes\ActePdf;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique ouverte par le QR code d'un acte signé : confirme que l'acte a bien été délivré par le greffe,
 * donne la version authentique et permet de comparer un fichier reçu (empreinte SHA-256).
 * Seul le code aléatoire imprimé sur l'acte y donne accès.
 */
class VerificationActeController extends AbstractController
{
    #[Route(path: '/verification-acte/{code}', name: 'acte_verification', requirements: ['code' => '[A-Fa-f0-9 ]{1,40}'], methods: ['GET', 'POST'])]
    public function verifier(Request $request, string $code, ActeRepository $actes): Response
    {
        $acte = $actes->parCode(strtoupper(str_replace(' ', '', $code)));
        $comparaison = null;
        if ($acte && $request->isMethod('POST')) {
            $fichier = $request->files->get('fichier');
            if ($fichier instanceof UploadedFile && $fichier->isValid() && $fichier->getSize() <= 20 * 1024 * 1024) {
                $comparaison = hash_file('sha256', $fichier->getPathname()) === $acte->getEmpreinte();
            } else {
                $this->addFlash('error', 'Choisissez le fichier PDF reçu (20 Mo au plus).');
            }
        }

        $reponse = $this->render('verification_acte/verifier.html.twig', [
            'acte' => $acte,
            'code' => ActePdf::formaterCode($acte?->getCodeVerification() ?? strtoupper(str_replace(' ', '', $code))),
            'comparaison' => $comparaison,
        ], new Response(null, $acte ? 200 : 404));
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $reponse;
    }

    #[Route(path: '/verification-acte/{code}/pdf', name: 'acte_verification_pdf', requirements: ['code' => '[A-Fa-f0-9]{16}'], methods: ['GET'])]
    public function pdf(string $code, ActeRepository $actes, ActePdf $pdf): Response
    {
        $acte = $actes->parCode(strtoupper($code));
        $contenu = $acte ? $pdf->signe($acte) : null;
        if ($contenu === null) {
            throw $this->createNotFoundException('Acte introuvable.');
        }

        return new Response($contenu, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="acte-' . $acte->getCodeVerification() . '.pdf"',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
