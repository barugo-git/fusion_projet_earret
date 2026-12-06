<?php

namespace App\Repository;

use App\Entity\ModeleActe;
use App\Entity\Structure;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ModeleActe>
 */
class ModeleActeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModeleActe::class);
    }

    /** Modèle de la chambre, à défaut le modèle commun (sans chambre). */
    public function pour(string $type, ?Structure $structure): ?ModeleActe
    {
        if ($structure) {
            $modele = $this->findOneBy(['type' => $type, 'structure' => $structure]);
            if ($modele) {
                return $modele;
            }
        }

        return $this->findOneBy(['type' => $type, 'structure' => null]);
    }
}
