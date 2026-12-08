<?php

namespace App\Twig;

use App\Service\FichiersTeleverses;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Liens vers les fichiers téléversés, servis par FichierController :
 *  - fichier(reference) : lien relatif, pour les pages de la plateforme ;
 *  - fichier_signe(reference, jours) : lien absolu signé et daté, pour un courriel dont le destinataire n'a ni
 *    compte ni session (60 jours par défaut ; ensuite, le document reste sur la page de suivi).
 * La référence peut contenir un sous-dossier ou l'ancien préfixe « uploads/ » : seul le nom du fichier compte.
 */
class FichierExtension extends AbstractExtension
{
    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly UriSigner $signataire,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('fichier', $this->lien(...)),
            new TwigFunction('fichier_signe', $this->lienSigne(...)),
        ];
    }

    public function lien(?string $reference): ?string
    {
        $nom = FichiersTeleverses::nom($reference);

        return $nom ? $this->urls->generate('fichier', ['nom' => $nom]) : null;
    }

    public function lienSigne(?string $reference, int $jours = 60): ?string
    {
        $nom = FichiersTeleverses::nom($reference);

        return $nom ? $this->signataire->sign(
            $this->urls->generate('fichier', ['nom' => $nom], UrlGeneratorInterface::ABSOLUTE_URL),
            new \DateInterval('P' . max(1, $jours) . 'D'),
        ) : null;
    }
}
