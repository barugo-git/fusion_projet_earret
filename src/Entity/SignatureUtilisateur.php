<?php

namespace App\Entity;

use App\Repository\SignatureUtilisateurRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7 as Uuid;

/**
 * Image de la signature manuscrite d'un signataire des actes du greffe (greffier en chef, intérimaire),
 * et, pour le greffier en chef, image du cachet du greffe. Les fichiers sont rangés hors du dossier public
 * (var/storage/signatures) : ils ne servent qu'à composer les PDF signés.
 * Table créée à la main : voir docs/base-de-donnees/mises-a-jour.md.
 */
#[ORM\Entity(repositoryClass: SignatureUtilisateurRepository::class)]
#[ORM\Table(name: 'signature_utilisateur')]
class SignatureUtilisateur
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(name: 'signature_fichier', length: 255, nullable: true)]
    private ?string $signatureFichier = null;

    #[ORM\Column(name: 'cachet_fichier', length: 255, nullable: true)]
    private ?string $cachetFichier = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(User $user)
    {
        $this->user = $user;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getSignatureFichier(): ?string
    {
        return $this->signatureFichier;
    }

    public function setSignatureFichier(?string $fichier): self
    {
        $this->signatureFichier = $fichier;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getCachetFichier(): ?string
    {
        return $this->cachetFichier;
    }

    public function setCachetFichier(?string $fichier): self
    {
        $this->cachetFichier = $fichier;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
