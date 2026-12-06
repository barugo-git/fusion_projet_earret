<?php

namespace App\Repository;

use App\Entity\SignatureUtilisateur;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SignatureUtilisateur>
 */
class SignatureUtilisateurRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SignatureUtilisateur::class);
    }

    public function pour(User $user): ?SignatureUtilisateur
    {
        return $this->findOneBy(['user' => $user]);
    }
}
