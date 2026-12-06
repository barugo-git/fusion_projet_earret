<?php

namespace App\Repository;

use App\Entity\Acte;
use App\Entity\Audience;
use App\Entity\Dossier;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Acte>
 */
class ActeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Acte::class);
    }

    /** @return Acte[] actes en attente de signature, les plus anciens d'abord */
    public function aSigner(): array
    {
        return $this->findBy(['statut' => Acte::STATUT_A_SIGNER], ['soumisAt' => 'ASC']);
    }

    /** @return Acte[] actes signés récemment (pour l'historique du signataire) */
    public function signesRecemment(int $nombre = 50): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.signeAt IS NOT NULL')
            ->orderBy('a.signeAt', 'DESC')
            ->setMaxResults($nombre)
            ->getQuery()
            ->getResult();
    }

    /** @return Acte[] */
    public function redigesPar(User $user): array
    {
        return $this->findBy(['redigePar' => $user], ['updatedAt' => 'DESC']);
    }

    /** @return Acte[] */
    public function duDossier(Dossier $dossier): array
    {
        return $this->findBy(['dossier' => $dossier], ['createdAt' => 'DESC']);
    }

    /** @return Acte[] */
    public function deLAudience(Audience $audience): array
    {
        return $this->findBy(['audience' => $audience], ['createdAt' => 'DESC']);
    }

    public function parCode(string $code): ?Acte
    {
        return $this->findOneBy(['codeVerification' => strtoupper(trim($code))]);
    }
}
