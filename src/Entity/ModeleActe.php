<?php

namespace App\Entity;

use App\Repository\ModeleActeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7 as Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Modèle d'acte du greffe signé par le greffier en chef (communication de pièces, rôle d'audience).
 * Un modèle par chambre ; le modèle sans chambre sert aux chambres qui n'ont pas le leur.
 * Le contenu est du HTML avec des balises entre accolades ({reference}, {requerant}…) remplacées à la création de l'acte.
 * Table créée à la main : voir docs/base-de-donnees/mises-a-jour.md.
 */
#[ORM\Entity(repositoryClass: ModeleActeRepository::class)]
#[ORM\Table(name: 'modele_acte')]
#[ORM\UniqueConstraint(name: 'UNIQ_MODELE_ACTE_TYPE_STRUCTURE', columns: ['type', 'structure_id'])]
class ModeleActe
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(length: 30)]
    #[Assert\Choice(choices: Acte::TYPES)]
    private ?string $type = null;

    #[ORM\ManyToOne(targetEntity: Structure::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Structure $structure = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Donnez un titre au modèle.')]
    private ?string $titre = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(message: 'Le modèle est vide.')]
    private ?string $contenu = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'updated_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy = null;

    public function __construct()
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function getTypeLibelle(): string
    {
        return Acte::LIBELLES[$this->type] ?? (string) $this->type;
    }

    public function getStructure(): ?Structure
    {
        return $this->structure;
    }

    public function setStructure(?Structure $structure): self
    {
        $this->structure = $structure;

        return $this;
    }

    public function getTitre(): ?string
    {
        return $this->titre;
    }

    public function setTitre(?string $titre): self
    {
        $this->titre = $titre;

        return $this;
    }

    public function getContenu(): ?string
    {
        return $this->contenu;
    }

    public function setContenu(?string $contenu): self
    {
        $this->contenu = $contenu;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    public function marquerModifie(?User $par): self
    {
        $this->updatedAt = new \DateTimeImmutable();
        $this->updatedBy = $par;

        return $this;
    }
}
