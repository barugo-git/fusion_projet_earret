<?php

namespace App\Entity;

use App\Repository\ActeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7 as Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Acte du greffe signé par le greffier en chef ou son intérimaire (pratique de la Cour, hors manuel) :
 * communication de pièces aux parties, rôle d'audience.
 *
 * Circuit : le greffier rédige l'acte à partir du modèle de sa chambre (brouillon) → il le soumet (à signer) →
 * le greffier en chef le signe, ou le renvoie pour correction → le système produit le PDF définitif avec la
 * signature, le cachet et un QR code de vérification (signé) → le greffier l'envoie aux parties (envoyé).
 * Table créée à la main : voir docs/base-de-donnees/mises-a-jour.md.
 */
#[ORM\Entity(repositoryClass: ActeRepository::class)]
#[ORM\Table(name: 'acte')]
class Acte
{
    public const TYPE_COMMUNICATION = 'communication_pieces';
    public const TYPE_ROLE = 'role_audience';
    public const TYPES = [self::TYPE_COMMUNICATION, self::TYPE_ROLE];
    public const LIBELLES = [
        self::TYPE_COMMUNICATION => 'Communication de pièces',
        self::TYPE_ROLE => 'Rôle d\'audience',
    ];

    public const STATUT_BROUILLON = 'brouillon';
    public const STATUT_A_SIGNER = 'a_signer';
    public const STATUT_A_CORRIGER = 'a_corriger';
    public const STATUT_SIGNE = 'signe';
    public const STATUT_ENVOYE = 'envoye';
    public const STATUTS = [
        self::STATUT_BROUILLON => 'Brouillon',
        self::STATUT_A_SIGNER => 'En attente de signature',
        self::STATUT_A_CORRIGER => 'À corriger',
        self::STATUT_SIGNE => 'Signé',
        self::STATUT_ENVOYE => 'Envoyé',
    ];

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(length: 30)]
    private ?string $type = null;

    #[ORM\ManyToOne(targetEntity: Dossier::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Dossier $dossier = null;

    #[ORM\ManyToOne(targetEntity: Audience::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Audience $audience = null;

    #[ORM\ManyToOne(targetEntity: Structure::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Structure $structure = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Donnez un titre à l\'acte.')]
    #[Assert\Length(max: 255)]
    private ?string $titre = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank(message: 'L\'acte est vide.')]
    private ?string $contenu = null;

    #[ORM\Column(length: 20)]
    private string $statut = self::STATUT_BROUILLON;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'redige_par_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $redigePar = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(name: 'soumis_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $soumisAt = null;

    /** Motif du renvoi au greffier par le signataire. */
    #[ORM\Column(name: 'commentaire_retour', type: Types::TEXT, nullable: true)]
    private ?string $commentaireRetour = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'signataire_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $signataire = null;

    /** Nom et qualité du signataire tels qu'imprimés sur l'acte (figés à la signature). */
    #[ORM\Column(name: 'mention_signature', length: 255, nullable: true)]
    private ?string $mentionSignature = null;

    #[ORM\Column(name: 'signe_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $signeAt = null;

    /** PDF signé, relatif au dossier de stockage privé (var/storage). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $fichier = null;

    /** Empreinte SHA-256 du PDF signé : permet de vérifier qu'une copie n'a pas été modifiée. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $empreinte = null;

    /** Code du QR de vérification (page publique). */
    #[ORM\Column(name: 'code_verification', length: 32, unique: true, nullable: true)]
    private ?string $codeVerification = null;

    #[ORM\Column(name: 'envoye_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $envoyeAt = null;

    /** Adresses auxquelles l'acte a été envoyé, une par ligne. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $destinataires = null;

    public function __construct(string $type)
    {
        $this->type = $type;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function getTypeLibelle(): string
    {
        return self::LIBELLES[$this->type] ?? (string) $this->type;
    }

    public function getDossier(): ?Dossier
    {
        return $this->dossier;
    }

    public function setDossier(?Dossier $dossier): self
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

    public function getStatut(): string
    {
        return $this->statut;
    }

    public function getStatutLibelle(): string
    {
        return self::STATUTS[$this->statut] ?? $this->statut;
    }

    public function estModifiable(): bool
    {
        return \in_array($this->statut, [self::STATUT_BROUILLON, self::STATUT_A_CORRIGER], true);
    }

    public function estSigne(): bool
    {
        return \in_array($this->statut, [self::STATUT_SIGNE, self::STATUT_ENVOYE], true);
    }

    public function getRedigePar(): ?User
    {
        return $this->redigePar;
    }

    public function setRedigePar(?User $redigePar): self
    {
        $this->redigePar = $redigePar;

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

    public function marquerModifie(): self
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getSoumisAt(): ?\DateTimeImmutable
    {
        return $this->soumisAt;
    }

    public function soumettre(): self
    {
        $this->statut = self::STATUT_A_SIGNER;
        $this->soumisAt = new \DateTimeImmutable();
        $this->commentaireRetour = null;

        return $this;
    }

    public function renvoyerPourCorrection(string $commentaire): self
    {
        $this->statut = self::STATUT_A_CORRIGER;
        $this->commentaireRetour = $commentaire;

        return $this;
    }

    public function getCommentaireRetour(): ?string
    {
        return $this->commentaireRetour;
    }

    public function getSignataire(): ?User
    {
        return $this->signataire;
    }

    public function getMentionSignature(): ?string
    {
        return $this->mentionSignature;
    }

    public function getSigneAt(): ?\DateTimeImmutable
    {
        return $this->signeAt;
    }

    /** Fige la signature : à appeler avant de produire le PDF définitif. */
    public function signer(User $signataire, string $mention, string $codeVerification): self
    {
        $this->statut = self::STATUT_SIGNE;
        $this->signataire = $signataire;
        $this->mentionSignature = $mention;
        $this->signeAt = new \DateTimeImmutable();
        $this->codeVerification = $codeVerification;

        return $this;
    }

    public function getFichier(): ?string
    {
        return $this->fichier;
    }

    public function setFichier(string $fichier, string $empreinte): self
    {
        $this->fichier = $fichier;
        $this->empreinte = $empreinte;

        return $this;
    }

    public function getEmpreinte(): ?string
    {
        return $this->empreinte;
    }

    public function getCodeVerification(): ?string
    {
        return $this->codeVerification;
    }

    public function getEnvoyeAt(): ?\DateTimeImmutable
    {
        return $this->envoyeAt;
    }

    public function getDestinataires(): ?string
    {
        return $this->destinataires;
    }

    /** @param string[] $adresses */
    public function marquerEnvoye(array $adresses): self
    {
        $this->statut = self::STATUT_ENVOYE;
        $this->envoyeAt = new \DateTimeImmutable();
        $this->destinataires = implode("\n", $adresses);

        return $this;
    }
}
