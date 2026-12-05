<?php

namespace App\Entity;

use App\Repository\AvocatBarreauRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\UuidV7 as Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Annuaire des avocats du barreau, tenu par l'administrateur (saisie ou import du tableau de l'Ordre).
 * Au dépôt d'un recours, le requérant y choisit son avocat et celui du défendeur : les coordonnées
 * sont fiables et réutilisées d'un dossier à l'autre.
 * Table créée à la main : voir docs/base-de-donnees/mises-a-jour.md.
 */
#[ORM\Entity(repositoryClass: AvocatBarreauRepository::class)]
#[ORM\Table(name: 'avocat_barreau')]
#[UniqueEntity(fields: ['numeroInscription'], message: 'Ce n° d\'inscription est déjà attribué à un autre avocat.')]
class AvocatBarreau
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
    private ?string $nom = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $prenoms = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $cabinet = null;

    #[ORM\Column(name: 'numero_inscription', length: 50, unique: true, nullable: true)]
    private ?string $numeroInscription = null;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email(message: 'Adresse email invalide.')]
    private ?string $email = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $telephone = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $adresse = null;

    /** Faux pour un avocat omis ou radié : il n'est plus proposé au dépôt des recours. */
    #[ORM\Column]
    private bool $actif = true;

    #[ORM\Column(name: 'created_at')]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(name: 'updated_at', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    /** Libellé public (liste du dépôt de recours) : ni email ni téléphone. */
    public function getLibelle(): string
    {
        return 'Me ' . trim(mb_strtoupper((string) $this->nom) . ' ' . $this->prenoms)
            . ($this->cabinet ? ' — ' . $this->cabinet : '');
    }

    public function getNom(): ?string
    {
        return $this->nom;
    }

    public function setNom(?string $nom): static
    {
        $this->nom = $nom !== null ? trim($nom) : null;

        return $this;
    }

    public function getPrenoms(): ?string
    {
        return $this->prenoms;
    }

    public function setPrenoms(?string $prenoms): static
    {
        $this->prenoms = $prenoms !== null && trim($prenoms) !== '' ? trim($prenoms) : null;

        return $this;
    }

    public function getCabinet(): ?string
    {
        return $this->cabinet;
    }

    public function setCabinet(?string $cabinet): static
    {
        $this->cabinet = $cabinet !== null && trim($cabinet) !== '' ? trim($cabinet) : null;

        return $this;
    }

    public function getNumeroInscription(): ?string
    {
        return $this->numeroInscription;
    }

    public function setNumeroInscription(?string $numeroInscription): static
    {
        $this->numeroInscription = $numeroInscription !== null && trim($numeroInscription) !== '' ? trim($numeroInscription) : null;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email !== null && trim($email) !== '' ? mb_strtolower(trim($email)) : null;

        return $this;
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function setTelephone(?string $telephone): static
    {
        $this->telephone = $telephone !== null && trim($telephone) !== '' ? trim($telephone) : null;

        return $this;
    }

    public function getAdresse(): ?string
    {
        return $this->adresse;
    }

    public function setAdresse(?string $adresse): static
    {
        $this->adresse = $adresse !== null && trim($adresse) !== '' ? trim($adresse) : null;

        return $this;
    }

    public function isActif(): bool
    {
        return $this->actif;
    }

    public function setActif(bool $actif): static
    {
        $this->actif = $actif;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
