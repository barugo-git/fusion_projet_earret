<?php

namespace App\Repository;

use App\Entity\DelegationSignature;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DelegationSignature>
 */
class DelegationSignatureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DelegationSignature::class);
    }

    /** Intérim en vigueur aujourd'hui pour ce greffier, s'il y en a un. */
    public function enVigueurPour(User $delegue): ?DelegationSignature
    {
        $aujourdhui = new \DateTimeImmutable('today');

        return $this->createQueryBuilder('d')
            ->andWhere('d.delegue = :delegue')
            ->andWhere('d.revoqueeAt IS NULL')
            ->andWhere('d.debut <= :jour AND d.fin >= :jour')
            ->setParameter('delegue', $delegue->getId()->toBinary())
            ->setParameter('jour', $aujourdhui->format('Y-m-d'))
            ->orderBy('d.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return DelegationSignature[] du plus récent au plus ancien */
    public function historique(): array
    {
        return $this->findBy([], ['createdAt' => 'DESC']);
    }
}
