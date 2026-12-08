<?php

namespace App\Entity;

use App\Repository\NotificationArretRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Notification d'un arrêt à un destinataire (manuel 4.1.2, 4.2, 4.3 : « Notification de l'arrêt aux parties et au
 * PG — 15 jours après signature ; bordereau, copies certifiées, registre »).
 *
 * Une ligne par destinataire : les parties, leurs avocats, le procureur général et l'avocat général du dossier.
 * Les destinataires dont l'adresse est connue reçoivent l'arrêt par courriel dès son dépôt ; pour les autres, le
 * greffe enregistre la notification faite par un autre moyen (remise en main propre, lettre recommandée…).
 * Tant que la date de notification est vide, la notification reste à faire.
 */
#[ORM\Entity(repositoryClass: NotificationArretRepository::class)]
#[ORM\Table(name: 'notification_arret')]
#[ORM\Index(name: 'IDX_NOTIFICATION_ARRET_ARRET', columns: ['arret_id', 'notifiee_at'])]
#[ORM\Index(name: 'IDX_NOTIFICATION_ARRET_ENREGISTREE_PAR', columns: ['enregistree_par_id'])]
class NotificationArret
{
    public const QUALITE_REQUERANT = 'Requérant';
    public const QUALITE_AVOCAT_REQUERANT = 'Avocat du requérant';
    public const QUALITE_DEFENDEUR = 'Défendeur';
    public const QUALITE_AVOCAT_DEFENDEUR = 'Avocat du défendeur';
    public const QUALITE_PROCUREUR_GENERAL = 'Procureur général';
    public const QUALITE_AVOCAT_GENERAL = 'Avocat général';

    public const MODE_COURRIEL = 'Courriel';
    public const MODES_MANUELS = ['Remise en main propre', 'Lettre recommandée', 'Signification par huissier', 'Autre moyen'];

    /** Délai de notification compté depuis la date de l'arrêt (manuel : « 15 jours après signature »). */
    public const DELAI_JOURS = 15;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Arrets::class, inversedBy: 'notifications')]
    #[ORM\JoinColumn(name: 'arret_id', nullable: false, onDelete: 'CASCADE')]
    private ?Arrets $arret = null;

    #[ORM\Column(length: 40)]
    private string $qualite;

    #[ORM\Column(length: 255)]
    private string $destinataire;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $mode = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $notifieeAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'enregistree_par_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $enregistreePar = null;

    /** Échec d'envoi, référence de la lettre, nom de la personne qui a reçu l'arrêt… */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $observation = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(Arrets $arret, string $qualite, string $destinataire, ?string $email)
    {
        $this->arret = $arret;
        $this->qualite = $qualite;
        $this->destinataire = $destinataire;
        $this->email = $email ? mb_strtolower(trim($email)) : null;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getArret(): ?Arrets
    {
        return $this->arret;
    }

    public function getQualite(): string
    {
        return $this->qualite;
    }

    public function getDestinataire(): string
    {
        return $this->destinataire;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getMode(): ?string
    {
        return $this->mode;
    }

    public function getNotifieeAt(): ?\DateTimeImmutable
    {
        return $this->notifieeAt;
    }

    public function getEnregistreePar(): ?User
    {
        return $this->enregistreePar;
    }

    public function getObservation(): ?string
    {
        return $this->observation;
    }

    public function setObservation(?string $observation): static
    {
        $this->observation = $observation !== null && trim($observation) !== '' ? mb_substr(trim($observation), 0, 255) : null;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isNotifiee(): bool
    {
        return $this->notifieeAt !== null;
    }

    public function notifier(string $mode, \DateTimeImmutable $le, ?User $par, ?string $observation = null): static
    {
        $this->mode = $mode;
        $this->notifieeAt = $le;
        $this->enregistreePar = $par;
        $this->setObservation($observation);

        return $this;
    }
}
