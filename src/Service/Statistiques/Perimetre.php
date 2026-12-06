<?php

namespace App\Service\Statistiques;

use App\Entity\User;

/**
 * Ce que l'utilisateur voit dans son tableau de bord, selon son rôle :
 *  - greffe   : greffier en chef, tous les dossiers (le greffe central les ouvre tous) ;
 *  - chambre  : président de chambre (PCA, PCJ), les dossiers de sa chambre ;
 *  - rapporteur : conseiller ou auditeur, les dossiers dont il est le rapporteur.
 * null : rôle sans tableau de bord statistique pour l'instant.
 */
final class Perimetre
{
    public const GREFFE = 'greffe';
    public const CHAMBRE = 'chambre';
    public const RAPPORTEUR = 'rapporteur';

    private function __construct(
        public readonly string $type,
        public readonly User $user,
        public readonly string $libelle,
    ) {
    }

    public static function pour(User $user): ?self
    {
        $roles = $user->getRoles();
        if (in_array('ROLE_GREFFIER_EN_CHEF', $roles, true)) {
            return new self(self::GREFFE, $user, 'Greffe central — tous les dossiers');
        }
        if (array_intersect(['ROLE_PCA', 'ROLE_PCJ'], $roles) && $user->getStructure()) {
            return new self(self::CHAMBRE, $user, (string) $user->getStructure()->getName());
        }
        if (array_intersect(['ROLE_CONSEILLER', 'ROLE_AUDITEUR'], $roles)) {
            return new self(self::RAPPORTEUR, $user, 'Mes dossiers de rapporteur');
        }

        return null;
    }

    /** Condition SQL sur l'alias « d » (table dossier) et ses paramètres. */
    public function condition(): array
    {
        return match ($this->type) {
            self::GREFFE => ['1 = 1', []],
            self::CHAMBRE => ['d.structure_id = :structure', ['structure' => $this->user->getStructure()->getId()->toBinary()]],
            self::RAPPORTEUR => [
                "EXISTS (SELECT 1 FROM user_dossier p WHERE p.dossier_id = d.id AND p.user_id = :moi AND p.profil = 'CONSEILLER RAPPORTEUR')",
                ['moi' => $this->user->getId()->toBinary()],
            ],
        };
    }
}
