<?php

namespace App\Entity;

use App\Repository\AnneeJudiciaireRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Année judiciaire : elle commence à la rentrée solennelle (date fixée chaque année) et finit la veille de la
 * rentrée suivante. Sert de période de référence aux statistiques.
 */
#[ORM\Entity(repositoryClass: AnneeJudiciaireRepository::class)]
#[ORM\Table(name: 'annee_judiciaire')]
#[UniqueEntity(fields: ['dateRentree'], message: 'Une année judiciaire commence déjà à cette date.')]
class AnneeJudiciaire
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Date de l'audience solennelle de rentrée. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, unique: true)]
    #[Assert\NotNull(message: 'Indiquez la date de la rentrée solennelle.')]
    private ?\DateTimeImmutable $dateRentree = null;

    /** Référence de l'ordonnance du Président fixant le calendrier des audiences (facultatif). */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $ordonnance = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDateRentree(): ?\DateTimeImmutable
    {
        return $this->dateRentree;
    }

    public function setDateRentree(?\DateTimeImmutable $dateRentree): static
    {
        $this->dateRentree = $dateRentree;

        return $this;
    }

    public function getOrdonnance(): ?string
    {
        return $this->ordonnance;
    }

    public function setOrdonnance(?string $ordonnance): static
    {
        $this->ordonnance = $ordonnance !== null && trim($ordonnance) !== '' ? trim($ordonnance) : null;

        return $this;
    }

    /** « 2026-2027 » : année de la rentrée et année suivante. */
    public function getLibelle(): string
    {
        $annee = (int) $this->dateRentree?->format('Y');

        return $annee . '-' . ($annee + 1);
    }

    public function __toString(): string
    {
        return $this->getLibelle();
    }
}
