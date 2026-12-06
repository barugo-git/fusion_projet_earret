<?php

namespace App\Service\Actes;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Fichiers privés des actes du greffe : images de signature et de cachet, PDF signés.
 * Rangés sous var/storage, hors du dossier public : ils ne sont jamais servis par une adresse directe.
 * À sauvegarder avec la base de données (voir docs/hebergement.md).
 */
class StockagePrive
{
    public const TYPES_IMAGE = ['image/png' => 'png', 'image/jpeg' => 'jpg'];
    public const TAILLE_MAX_IMAGE = 2 * 1024 * 1024;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/storage')]
        private readonly string $racine,
    ) {
    }

    /** Enregistre un contenu et renvoie son chemin relatif. */
    public function ecrire(string $sousDossier, string $contenu, string $extension): string
    {
        $dossier = $this->racine . '/' . $sousDossier;
        if (!is_dir($dossier) && !mkdir($dossier, 0750, true) && !is_dir($dossier)) {
            throw new \RuntimeException('Impossible de créer le dossier de stockage ' . $sousDossier);
        }
        $relatif = $sousDossier . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
        if (file_put_contents($this->racine . '/' . $relatif, $contenu) === false) {
            throw new \RuntimeException('Impossible d\'enregistrer le fichier.');
        }

        return $relatif;
    }

    /**
     * Image de signature ou de cachet : PNG ou JPEG de 2 Mo au plus, contrôlée sur son contenu réel.
     *
     * @throws \InvalidArgumentException message affichable à l'utilisateur
     */
    public function enregistrerImage(UploadedFile $fichier, string $sousDossier): string
    {
        if (!$fichier->isValid()) {
            throw new \InvalidArgumentException('Le fichier n\'a pas pu être téléversé.');
        }
        if ($fichier->getSize() > self::TAILLE_MAX_IMAGE) {
            throw new \InvalidArgumentException('L\'image dépasse 2 Mo.');
        }
        $contenu = (string) file_get_contents($fichier->getPathname());
        $infos = @getimagesizefromstring($contenu);
        $extension = $infos ? (self::TYPES_IMAGE[$infos['mime']] ?? null) : null;
        if ($extension === null) {
            throw new \InvalidArgumentException('Choisissez une image PNG ou JPEG (de préférence PNG à fond transparent).');
        }

        return $this->ecrire($sousDossier, $contenu, $extension);
    }

    public function lire(string $relatif): ?string
    {
        $chemin = $this->chemin($relatif);

        return $chemin !== null && is_file($chemin) ? (string) file_get_contents($chemin) : null;
    }

    /** Image en data URI, pour l'intégrer à un PDF ou à une page sans adresse publique. */
    public function dataUri(?string $relatif): ?string
    {
        if (!$relatif || null === $contenu = $this->lire($relatif)) {
            return null;
        }
        $infos = @getimagesizefromstring($contenu);

        return $infos ? 'data:' . $infos['mime'] . ';base64,' . base64_encode($contenu) : null;
    }

    public function supprimer(?string $relatif): void
    {
        $chemin = $relatif ? $this->chemin($relatif) : null;
        if ($chemin !== null && is_file($chemin)) {
            @unlink($chemin);
        }
    }

    /** Chemin absolu, en refusant toute sortie du dossier de stockage. */
    private function chemin(string $relatif): ?string
    {
        if ($relatif === '' || str_contains($relatif, '..') || str_starts_with($relatif, '/') || str_contains($relatif, '\\')) {
            return null;
        }

        return $this->racine . '/' . $relatif;
    }
}
