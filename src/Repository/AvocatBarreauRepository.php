<?php

namespace App\Repository;

use App\Entity\AvocatBarreau;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AvocatBarreau>
 */
class AvocatBarreauRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AvocatBarreau::class);
    }

    /** Avocats proposés au dépôt d'un recours. */
    public function actifsQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('a')
            ->where('a.actif = true')
            ->orderBy('a.nom', 'ASC')
            ->addOrderBy('a.prenoms', 'ASC');
    }

    /** Recherche de l'écran d'administration (nom, prénoms, cabinet, email, n° d'inscription). */
    public function rechercher(?string $terme, int $page, int $parPage): array
    {
        $qb = $this->createQueryBuilder('a')->orderBy('a.nom', 'ASC')->addOrderBy('a.prenoms', 'ASC');
        if ($terme !== null && trim($terme) !== '') {
            $qb->andWhere('a.nom LIKE :t OR a.prenoms LIKE :t OR a.cabinet LIKE :t OR a.email LIKE :t OR a.numeroInscription LIKE :t')
                ->setParameter('t', '%' . addcslashes(trim($terme), '%_') . '%');
        }
        $total = (int) (clone $qb)->select('COUNT(a.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        $avocats = $qb->setFirstResult(($page - 1) * $parPage)->setMaxResults($parPage)->getQuery()->getResult();

        return [$avocats, $total];
    }
}
