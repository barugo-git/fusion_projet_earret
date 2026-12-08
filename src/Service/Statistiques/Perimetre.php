<?php

namespace App\Service\Statistiques;

use App\Controller\PresidentChambreController;
use App\Entity\User;

/**
 * Ce que l'utilisateur voit dans son tableau de bord, selon son rôle :
 *  - cour        : Président de la Cour suprême, toute la Cour (consultation) ;
 *  - greffe      : greffier en chef, tous les dossiers (le greffe central les ouvre tous) ;
 *  - chambre     : président de chambre (PCA, PCJ), les dossiers de sa chambre ;
 *  - section     : président de section, les dossiers qui lui ont été transmis ;
 *  - rapporteur  : conseiller ou auditeur, les dossiers dont il est le rapporteur ;
 *  - greffier    : greffier, les dossiers dont il est le greffier ;
 *  - orientation : bureau d'orientation, les recours déposés ;
 *  - parquet     : procureur général, les dossiers communiqués au Parquet ;
 *  - avocat      : avocat général, les dossiers qui lui sont confiés.
 * null : rôle sans tableau de bord juridictionnel (administrateur, comptes sans rôle métier).
 */
final class Perimetre
{
    public const COUR = 'cour';
    public const GREFFE = 'greffe';
    public const CHAMBRE = 'chambre';
    public const SECTION = 'section';
    public const RAPPORTEUR = 'rapporteur';
    public const GREFFIER = 'greffier';
    public const ORIENTATION = 'orientation';
    public const PARQUET = 'parquet';
    public const AVOCAT = 'avocat';

    private function __construct(
        public readonly string $type,
        public readonly User $user,
        public readonly string $libelle,
    ) {
    }

    public static function pour(User $user): ?self
    {
        $a = fn (string ...$roles) => (bool) array_intersect($roles, $user->getRoles());

        return match (true) {
            $a('ROLE_PCS') => new self(self::COUR, $user, 'Cour suprême — toutes les chambres'),
            $a('ROLE_GREFFIER_EN_CHEF') => new self(self::GREFFE, $user, 'Greffe central — tous les dossiers'),
            $a('ROLE_PCA', 'ROLE_PCJ') && $user->getStructure() !== null => new self(self::CHAMBRE, $user, (string) $user->getStructure()->getName()),
            $a('ROLE_PRESIDENT_DE_SECTION') => new self(self::SECTION, $user, 'Dossiers transmis à ma section'),
            $a('ROLE_PROCUREUR_GENERAL') => new self(self::PARQUET, $user, 'Parquet général — dossiers communiqués'),
            $a('ROLE_AVOCAT_GENERAL') => new self(self::AVOCAT, $user, 'Mes dossiers d\'avocat général'),
            $a('ROLE_CONSEILLER', 'ROLE_AUDITEUR') => new self(self::RAPPORTEUR, $user, 'Mes dossiers de rapporteur'),
            $a('ROLE_GREFFIER') => new self(self::GREFFIER, $user, 'Mes dossiers de greffier'),
            $a('ROLE_BUREAU_ORIENTATION') => new self(self::ORIENTATION, $user, 'Bureau d\'orientation — recours déposés'),
            default => null,
        };
    }

    /** Condition SQL sur l'alias « d » (table dossier) et ses paramètres. */
    public function condition(): array
    {
        $moi = ['moi' => $this->user->getId()->toBinary()];
        $membre = fn (string $profil) => "EXISTS (SELECT 1 FROM user_dossier p WHERE p.dossier_id = d.id AND p.user_id = :moi AND p.profil = '$profil')";

        return match ($this->type) {
            self::COUR, self::GREFFE, self::ORIENTATION => ['1 = 1', []],
            self::CHAMBRE => ['d.structure_id = :structure', ['structure' => $this->user->getStructure()->getId()->toBinary()]],
            self::SECTION => [
                'EXISTS (SELECT 1 FROM affecter_user t WHERE t.dossier_id = d.id AND t.destinataire_id = :moi AND t.motif = :transmission)',
                $moi + ['transmission' => PresidentChambreController::MOTIF_TRANSMISSION_SECTION],
            ],
            self::RAPPORTEUR => [$membre('CONSEILLER RAPPORTEUR'), $moi],
            self::GREFFIER => [$membre('GREFFIER'), $moi],
            self::AVOCAT => [$membre('AVOCAT GENERAL'), $moi],
            self::PARQUET => [
                "EXISTS (SELECT 1 FROM affecter_structure x JOIN structure sx ON sx.id = x.structure_id WHERE x.dossier_id = d.id AND sx.code_structure = 'PG')",
                [],
            ],
        };
    }

    /** Étapes du manuel utiles à ce rôle, dans l'ordre du tableau des délais. */
    public function etapesDuManuel(): array
    {
        return match ($this->type) {
            self::COUR, self::GREFFE, self::CHAMBRE => array_keys(DelaisManuel::ETAPES),
            self::SECTION => ['affectation', 'instruction', 'conclusions', 'avis_audience'],
            self::RAPPORTEUR => ['instruction', 'conclusions'],
            self::GREFFIER => ['instruction', 'avis_audience', 'arret', 'notification'],
            self::PARQUET, self::AVOCAT => ['conclusions'],
            self::ORIENTATION => ['ouverture'],
        };
    }
}
