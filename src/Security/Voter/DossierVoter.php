<?php

namespace App\Security\Voter;

use App\Entity\Dossier;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Qui peut consulter un dossier dans le back-office (« DOSSIER_VOIR ») :
 *  - Président de la Cour suprême et greffier en chef : tous les dossiers ;
 *  - président de chambre (PCA, PCJ) : les dossiers de sa chambre ;
 *  - bureau d'orientation : les recours pas encore ouverts par le greffe ;
 *  - procureur général : les dossiers transmis au Parquet général ;
 *  - toute personne rattachée au dossier : membre (rapporteur, greffier, avocat général), greffier ou rapporteur
 *    désigné, destinataire d'une transmission (président de section, greffier chargé de l'ouverture), auteur de la saisie ;
 *  - président de section : en plus, les dossiers affectés à sa section.
 * L'administrateur technique n'a pas accès aux dossiers (sauf s'il a aussi un rôle juridictionnel).
 * Les parties consultent leur dossier par le code de suivi (AccesPartie), hors de ce voteur.
 */
final class DossierVoter extends Voter
{
    public const VOIR = 'DOSSIER_VOIR';

    public function __construct(
        private readonly AccessDecisionManagerInterface $decisions,
        private readonly Connection $db,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::VOIR && $subject instanceof Dossier;
    }

    /** @param Dossier $dossier */
    protected function voteOnAttribute(string $attribute, mixed $dossier, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || $dossier->getId() === null) {
            return false;
        }
        $role = fn (string $r) => $this->decisions->decide($token, [$r]);

        if ($role('ROLE_PCS') || $role('ROLE_GREFFIER_EN_CHEF')) {
            return true;
        }
        if (($role('ROLE_PCA') || $role('ROLE_PCJ')) && $user->getStructure() && $dossier->getStructure()
            && $user->getStructure()->getId()->equals($dossier->getStructure()->getId())) {
            return true;
        }
        if ($role('ROLE_BUREAU_ORIENTATION') && $dossier->getDateOuverture() === null) {
            return true;
        }

        $moi = $user->getId()->toBinary();
        $conditions = [
            'EXISTS (SELECT 1 FROM user_dossier ud WHERE ud.dossier_id = d.id AND ud.user_id = :moi)',
            'EXISTS (SELECT 1 FROM affecter_section a WHERE a.dossier_id = d.id AND (a.greffier_id = :moi OR a.conseiller_rapporteur_id = :moi))',
            'EXISTS (SELECT 1 FROM affecter_user t WHERE t.dossier_id = d.id AND t.destinataire_id = :moi)',
            'd.created_by_id = :moi',
        ];
        $params = ['dossier' => $dossier->getId()->toBinary(), 'moi' => $moi];
        if ($role('ROLE_PRESIDENT_DE_SECTION') && $user->getSections()) {
            $conditions[] = 'EXISTS (SELECT 1 FROM affecter_section s WHERE s.dossier_id = d.id AND s.section_id = :section)';
            $params['section'] = $user->getSections()->getId()->toBinary();
        }
        if ($role('ROLE_PROCUREUR_GENERAL')) {
            $conditions[] = "EXISTS (SELECT 1 FROM affecter_structure x JOIN structure sx ON sx.id = x.structure_id
                                      WHERE x.dossier_id = d.id AND sx.code_structure = 'PG')";
        }

        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM dossier d WHERE d.id = :dossier AND (' . implode(' OR ', $conditions) . ')',
            $params,
        );
    }
}
