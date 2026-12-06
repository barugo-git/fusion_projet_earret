<?php

namespace App\Repository;

use App\Entity\AnneeJudiciaire;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AnneeJudiciaire> */
class AnneeJudiciaireRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AnneeJudiciaire::class);
    }

    /** @return AnneeJudiciaire[] de la plus récente à la plus ancienne */
    public function toutes(): array
    {
        return $this->findBy([], ['dateRentree' => 'DESC']);
    }
}
