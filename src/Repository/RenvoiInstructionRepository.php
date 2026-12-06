<?php

namespace App\Repository;

use App\Entity\Dossier;
use App\Entity\RenvoiInstruction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RenvoiInstruction>
 */
class RenvoiInstructionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RenvoiInstruction::class);
    }

    /** Renvoi en cours (dossier pas encore remis au rôle), s'il y en a un. */
    public function enCours(Dossier $dossier): ?RenvoiInstruction
    {
        return $this->findOneBy(['dossier' => $dossier, 'retourRoleAt' => null], ['createdAt' => 'DESC']);
    }

    /** @return RenvoiInstruction[] du plus récent au plus ancien */
    public function historique(Dossier $dossier): array
    {
        return $this->findBy(['dossier' => $dossier], ['createdAt' => 'DESC']);
    }

    /**
     * Renvois en cours parmi les dossiers donnés, indexés par id de dossier (pour les listes).
     *
     * @param Dossier[] $dossiers
     * @return array<string, RenvoiInstruction>
     */
    public function enCoursParDossier(array $dossiers): array
    {
        if ($dossiers === []) {
            return [];
        }
        $renvois = $this->createQueryBuilder('r')
            ->andWhere('r.dossier IN (:dossiers)')
            ->andWhere('r.retourRoleAt IS NULL')
            ->setParameter('dossiers', array_map(static fn (Dossier $d) => $d->getId()->toBinary(), $dossiers))
            ->getQuery()
            ->getResult();
        $parDossier = [];
        foreach ($renvois as $renvoi) {
            $parDossier[(string) $renvoi->getDossier()->getId()] = $renvoi;
        }

        return $parDossier;
    }
}
