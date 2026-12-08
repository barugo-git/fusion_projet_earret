<?php

namespace App\Service;

use App\Entity\Dossier;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Fichiers téléversés (pièces, mémoires, arrêts, preuves de consignation, rôles d'audience, modèles et rapports).
 *
 * Ils sont rangés sous var/uploads, hors du dossier public : aucun n'a d'adresse directe. Ils sont servis par
 * FichierController, qui vérifie le droit d'accès (compte connecté, partie qui a ouvert son dossier avec son code de
 * suivi, ou lien signé d'un courriel). Avant, ils étaient dans public/uploads et quiconque avait le lien les ouvrait.
 *
 * Un fichier est désigné par son seul nom : les noms sont uniques (suffixe uniqid) et la base les enregistre tantôt
 * avec, tantôt sans le sous-dossier. Le fichier est cherché dans chacun des sous-dossiers.
 */
class FichiersTeleverses
{
    public const SOUS_DOSSIERS = ['', 'piecesJointes', 'consignations', 'calendrier', 'rapports', 'models'];

    public function __construct(
        #[Autowire('%upload_directory%')]
        private readonly string $racine,
    ) {
    }

    /** Nom du fichier sans dossier, ou null si la référence est vide ou suspecte (fichier caché, caractère de contrôle). */
    public static function nom(?string $reference): ?string
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return null;
        }
        $nom = basename(str_replace('\\', '/', $reference));

        return $nom === '' || $nom === '..' || str_starts_with($nom, '.') || preg_match('/[\x00-\x1F\x7F]/', $nom) ? null : $nom;
    }

    /** Chemin absolu du fichier, ou null s'il n'existe dans aucun sous-dossier. */
    public function chemin(?string $reference): ?string
    {
        $nom = self::nom($reference);
        if ($nom === null) {
            return null;
        }
        foreach (self::SOUS_DOSSIERS as $sousDossier) {
            $chemin = $this->racine . ($sousDossier === '' ? '' : '/' . $sousDossier) . '/' . $nom;
            if (is_file($chemin)) {
                return $chemin;
            }
        }

        return null;
    }

    /**
     * Fichiers d'un dossier qu'une partie peut ouvrir avec son code de suivi : ceux de sa page de suivi (mémoires
     * échangés, conclusions du Parquet communiquées, reçu de consignation, rôle d'audience, arrêts).
     *
     * @return list<string> noms de fichiers
     */
    public static function visiblesParLesParties(Dossier $dossier): array
    {
        $references = [
            $dossier->getUrlMemoireAmpliatif(),
            $dossier->getUrlMemoireEnDefense(),
            $dossier->getPreuveConsignation(),
            $dossier->getCalendrier(),
            $dossier->getCommunicationConclusions() ? $dossier->getConclusionsParquet()?->getUrl() : null,
        ];
        foreach ($dossier->getArrets() as $arret) {
            $references[] = $arret->getArret();
            $references[] = $arret->getForclusion();
        }

        return array_values(array_unique(array_filter(array_map(self::nom(...), $references))));
    }
}
