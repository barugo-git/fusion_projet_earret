<?php

namespace App\Entity;

use App\Repository\DelegationSignatureRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7 as Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Intérim de signature : le greffier en chef désigne un greffier qui signe les actes à sa place pendant
 * une période (« Pour le Greffier en chef, P.O. … »). Révocable à tout moment.
 * Table créée à la main : voir docs/base-de-donnees/mises-a-jour.md.
 */
#[ORM\Entity(repositoryClass: DelegationSignatureRepository::class)]
#[ORM\Table(name: 'delegation_signature')]
class DelegationSignature
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'delegant_id', nullable: false, onDelete: 'CASCADE')]
    private ?User $delegant = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'delegue_id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: 'Choisissez le greffier intérimaire.')]
    private ?User $delegue = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull(message: 'Indiquez le début de l\'intérim.')]
    private ?\DateTimeImmutable $debut = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull(message: 'Indiquez la fin de l\'intérim.')]
    #[Assert\GreaterThanOrEqual(propertyPath: 'debut', message: 'La fin de l\'intérim doit suivre son début.')]
    private ?\DateTimeImmutable $fin = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(name: 'revoquee_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revoqueeAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->debut = new \DateTimeImmutable('today');
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getDelegant(): ?User
    {
        return $this->delegant;
    }

    public function setDelegant(User $delegant): self
    {
        $this->delegant = $delegant;

        return $this;
    }

    public function getDelegue(): ?User
    {
        return $this->delegue;
    }

    public function setDelegue(?User $delegue): self
    {
        $this->delegue = $delegue;

        return $this;
    }

    public function getDebut(): ?\DateTimeImmutable
    {
        return $this->debut;
    }

    public function setDebut(?\DateTimeImmutable $debut): self
    {
        $this->debut = $debut;

        return $this;
    }

    public function getFin(): ?\DateTimeImmutable
    {
        return $this->fin;
    }

    public function setFin(?\DateTimeImmutable $fin): self
    {
        $this->fin = $fin;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRevoqueeAt(): ?\DateTimeImmutable
    {
        return $this->revoqueeAt;
    }

    public function revoquer(): self
    {
        $this->revoqueeAt = new \DateTimeImmutable();

        return $this;
    }

    public function estActive(?\DateTimeImmutable $jour = null): bool
    {
        $jour = ($jour ?? new \DateTimeImmutable())->setTime(0, 0);

        return $this->revoqueeAt === null && $this->debut <= $jour && $jour <= $this->fin;
    }
}
