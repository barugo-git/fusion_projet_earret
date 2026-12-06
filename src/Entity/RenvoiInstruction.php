<?php

namespace App\Entity;

use App\Repository\RenvoiInstructionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7 as Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Renvoi d'un dossier à l'instruction décidé en audience par la formation de jugement (pratique de la Cour,
 * hors manuel de procédures) : une partie soutient ne pas avoir reçu une pièce (mémoire ampliatif, mémoire
 * en défense…) et les conseillers estiment la demande fondée.
 *
 * Le greffier du dossier enregistre la décision ; le dossier revient au même rapporteur qui ordonne la
 * communication de la pièce. Une fois la mesure exécutée par le greffe, le rapporteur remet le dossier au
 * rôle : il retrouve l'état qu'il avait avant l'audience (rapport et conclusions du Parquet déjà déposés).
 * Table créée à la main : voir docs/base-de-donnees/mises-a-jour.md.
 */
#[ORM\Entity(repositoryClass: RenvoiInstructionRepository::class)]
#[ORM\Table(name: 'renvoi_instruction')]
class RenvoiInstruction
{
    public const DEMANDE_PAR = [
        'Le requérant ou son avocat' => 'requerant',
        'Le défendeur ou son avocat' => 'defendeur',
        'La formation, d\'office' => 'office',
    ];

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(targetEntity: Dossier::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Dossier $dossier = null;

    /** Audience au cours de laquelle le renvoi a été décidé. */
    #[ORM\ManyToOne(targetEntity: Audience::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Audience $audience = null;

    #[ORM\Column(name: 'date_decision', type: Types::DATE_IMMUTABLE)]
    #[Assert\NotNull(message: 'Indiquez la date de la décision.')]
    #[Assert\LessThanOrEqual('today', message: 'La décision ne peut pas être datée dans le futur.')]
    private ?\DateTimeImmutable $dateDecision = null;

    #[ORM\Column(name: 'demande_par', length: 20)]
    #[Assert\Choice(choices: self::DEMANDE_PAR, message: 'Choisissez qui a demandé le renvoi.')]
    private ?string $demandePar = null;

    #[ORM\Column(name: 'pieces_non_recues', length: 255)]
    #[Assert\NotBlank(message: 'Indiquez la ou les pièces non reçues.')]
    #[Assert\Length(max: 255)]
    private ?string $piecesNonRecues = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $motif = null;

    /** État et statut du dossier avant le renvoi : rétablis au retour au rôle. */
    #[ORM\Column(name: 'etat_avant', length: 50)]
    private ?string $etatAvant = null;

    #[ORM\Column(name: 'statut_avant', length: 255, nullable: true)]
    private ?string $statutAvant = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'enregistre_par_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $enregistrePar = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(name: 'retour_role_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $retourRoleAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'retour_role_par_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $retourRolePar = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->dateDecision = new \DateTimeImmutable('today');
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getDossier(): ?Dossier
    {
        return $this->dossier;
    }

    public function setDossier(Dossier $dossier): self
    {
        $this->dossier = $dossier;

        return $this;
    }

    public function getAudience(): ?Audience
    {
        return $this->audience;
    }

    public function setAudience(?Audience $audience): self
    {
        $this->audience = $audience;

        return $this;
    }

    public function getDateDecision(): ?\DateTimeImmutable
    {
        return $this->dateDecision;
    }

    public function setDateDecision(?\DateTimeImmutable $dateDecision): self
    {
        $this->dateDecision = $dateDecision;

        return $this;
    }

    public function getDemandePar(): ?string
    {
        return $this->demandePar;
    }

    public function setDemandePar(?string $demandePar): self
    {
        $this->demandePar = $demandePar;

        return $this;
    }

    public function getDemandeParLibelle(): string
    {
        return (string) array_search($this->demandePar, self::DEMANDE_PAR, true);
    }

    public function getPiecesNonRecues(): ?string
    {
        return $this->piecesNonRecues;
    }

    public function setPiecesNonRecues(?string $piecesNonRecues): self
    {
        $this->piecesNonRecues = $piecesNonRecues !== null ? trim($piecesNonRecues) : null;

        return $this;
    }

    public function getMotif(): ?string
    {
        return $this->motif;
    }

    public function setMotif(?string $motif): self
    {
        $this->motif = $motif !== null && trim($motif) !== '' ? trim($motif) : null;

        return $this;
    }

    public function getEtatAvant(): ?string
    {
        return $this->etatAvant;
    }

    public function setEtatAvant(string $etatAvant): self
    {
        $this->etatAvant = $etatAvant;

        return $this;
    }

    public function getStatutAvant(): ?string
    {
        return $this->statutAvant;
    }

    public function setStatutAvant(?string $statutAvant): self
    {
        $this->statutAvant = $statutAvant;

        return $this;
    }

    public function getEnregistrePar(): ?User
    {
        return $this->enregistrePar;
    }

    public function setEnregistrePar(?User $enregistrePar): self
    {
        $this->enregistrePar = $enregistrePar;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRetourRoleAt(): ?\DateTimeImmutable
    {
        return $this->retourRoleAt;
    }

    public function getRetourRolePar(): ?User
    {
        return $this->retourRolePar;
    }

    public function marquerRetourAuRole(?User $par): self
    {
        $this->retourRoleAt = new \DateTimeImmutable();
        $this->retourRolePar = $par;

        return $this;
    }

    public function estEnCours(): bool
    {
        return $this->retourRoleAt === null;
    }
}
