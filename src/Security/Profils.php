<?php

namespace App\Security;

/** Libellés lisibles des rôles (profils) de la plateforme. */
final class Profils
{
    public const LIBELLES = [
        'ROLE_SUPER_ADMIN' => 'Administrateur',
        'ROLE_PCS' => 'Président de la Cour suprême',
        'ROLE_PCA' => 'Président de la chambre administrative',
        'ROLE_PCJ' => 'Président de la chambre judiciaire',
        'ROLE_PRESIDENT_DE_STRUCTURE' => 'Président de structure',
        'ROLE_PRESIDENT_DE_SECTION' => 'Président de section',
        'ROLE_CONSEILLER' => 'Conseiller',
        'ROLE_AUDITEUR' => 'Auditeur',
        'ROLE_GREFFIER_EN_CHEF' => 'Greffier en chef',
        'ROLE_GREFFIER' => 'Greffier',
        'ROLE_BUREAU_ORIENTATION' => "Bureau d'orientation",
        'ROLE_PROCUREUR_GENERAL' => 'Procureur général',
        'ROLE_AVOCAT_GENERAL' => 'Avocat général',
    ];

    public static function libelle(string $role): string
    {
        return self::LIBELLES[$role] ?? ucfirst(strtolower(str_replace('_', ' ', preg_replace('/^ROLE_/', '', $role))));
    }
}
