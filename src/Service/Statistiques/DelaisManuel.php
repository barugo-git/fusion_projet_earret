<?php

namespace App\Service\Statistiques;

/**
 * Délais d'exécution fixés par le manuel de procédures de la Cour suprême, partie IV
 * (tableaux 4.1.2 « toutes chambres », 4.2 « chambre administrative », 4.3 « chambre judiciaire »).
 * « mesure » : null quand la plateforme n'enregistre pas les dates nécessaires.
 */
final class DelaisManuel
{
    public const ETAPES = [
        'ouverture' => [
            'libelle' => 'Ouverture du dossier',
            'acteur' => 'Greffe',
            'depuis' => 'réception du recours',
            'delai' => 'PT24H', 'texte' => '24 h après réception',
            'reference' => '4.1.2, 4.2, 4.3', 'mesure' => true,
        ],
        'affectation' => [
            'libelle' => 'Désignation du rapporteur',
            'acteur' => 'Président de chambre',
            'depuis' => 'ouverture du dossier',
            'delai' => 'PT24H', 'texte' => '24 h',
            'reference' => '4.1.2, 4.2, 4.3', 'mesure' => true,
        ],
        'instruction' => [
            'libelle' => 'Instruction',
            'acteur' => 'Conseiller rapporteur',
            'depuis' => 'désignation du rapporteur',
            'delai' => 'P6M', 'texte' => '6 mois sauf urgence',
            'reference' => '4.1.2, 4.2, 4.3', 'mesure' => true,
        ],
        'conclusions' => [
            'libelle' => 'Conclusions du Parquet général',
            'acteur' => 'Parquet général',
            'depuis' => 'transmission au Parquet',
            'delai' => 'P2M', 'texte' => '2 mois sauf urgence',
            'reference' => '4.2, 4.3', 'mesure' => true,
        ],
        'avis_audience' => [
            'libelle' => 'Rôle et avis d\'audience',
            'acteur' => 'Greffe',
            'depuis' => 'envoi, avant la date d\'audience',
            'delai' => 'P15D', 'texte' => '15 jours avant l\'audience',
            'reference' => '4.1.2, 4.2, 4.3', 'mesure' => true,
        ],
        'arret' => [
            'libelle' => 'Dépôt de la minute de l\'arrêt',
            'acteur' => 'Formation de jugement / greffe',
            'depuis' => 'prononcé, jusqu\'au dépôt de la minute signée',
            'delai' => 'P7D', 'texte' => '7 jours après le prononcé',
            'reference' => '4.1.2, 4.3', 'mesure' => true,
        ],
        'notification' => [
            'libelle' => 'Notification de l\'arrêt',
            'acteur' => 'Greffe',
            'depuis' => 'date de l\'arrêt, jusqu\'au dernier destinataire notifié',
            'delai' => 'P15D', 'texte' => '15 jours',
            'reference' => '4.1.2, 4.2, 4.3', 'mesure' => true,
        ],
        'publication' => [
            'libelle' => 'Publication et archivage',
            'acteur' => 'Greffe / Documentation',
            'depuis' => 'arrêt',
            'delai' => 'P30D', 'texte' => '30 jours',
            'reference' => '4.1.2, 4.3', 'mesure' => null,
        ],
    ];

    /** Échéance d'une étape commencée à $debut. */
    public static function echeance(string $etape, \DateTimeInterface $debut): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($debut)->add(new \DateInterval(self::ETAPES[$etape]['delai']));
    }

    public static function dansLeDelai(string $etape, \DateTimeInterface $debut, \DateTimeInterface $fin): bool
    {
        return $fin <= self::echeance($etape, $debut);
    }
}
