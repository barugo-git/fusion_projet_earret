<?php

namespace App\Entity;

use App\Repository\ArretsRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7 as Uuid;

#[ORM\Entity(repositoryClass: ArretsRepository::class)]
class Arrets
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'arrets')]
    private $CreatedBy;

    #[ORM\ManyToOne(targetEntity: Dossier::class, inversedBy: 'arrets')]
    private $dossier;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private $dateArret;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $titrage;

    #[ORM\Column(type: 'text', nullable: true)]
    private $resume;

    #[ORM\Column(type: 'text', nullable: true)]
    private $commentaire;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $arret;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $numArret;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $forclusion;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $type;

    /** Dépôt de la minute signée sur la plateforme ; « dateArret » est la date du prononcé. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deposeeAt = null;

    public function getDeposeeAt(): ?\DateTimeImmutable
    {
        return $this->deposeeAt;
    }

    public function setDeposeeAt(?\DateTimeImmutable $deposeeAt): self
    {
        $this->deposeeAt = $deposeeAt;

        return $this;
    }

    /** Jours écoulés entre le prononcé et le dépôt de la minute (manuel : 7 jours au plus). */
    public function getJoursAvantDepot(): ?int
    {
        if (!$this->dateArret || !$this->deposeeAt) {
            return null;
        }

        return (int) \DateTimeImmutable::createFromInterface($this->dateArret)->setTime(0, 0)->diff($this->deposeeAt->setTime(0, 0))->format('%r%a');
    }

    public function isMinuteHorsDelai(): bool
    {
        return ($this->getJoursAvantDepot() ?? 0) > DeliberationDossiers::DELAI_MINUTE_JOURS;
    }

    /** @var Collection<int, NotificationArret> */
    #[ORM\OneToMany(targetEntity: NotificationArret::class, mappedBy: 'arret', cascade: ['persist'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $notifications;

    public function __construct()
    {
        $this->notifications = new ArrayCollection();
    }

    /** @return Collection<int, NotificationArret> */
    public function getNotifications(): Collection
    {
        return $this->notifications;
    }

    public function addNotification(NotificationArret $notification): self
    {
        if (!$this->notifications->contains($notification)) {
            $this->notifications->add($notification);
        }

        return $this;
    }

    /** @return NotificationArret[] notifications encore à faire */
    public function getNotificationsAFaire(): array
    {
        return array_values($this->notifications->filter(fn (NotificationArret $n) => !$n->isNotifiee())->toArray());
    }

    /** Fin du délai de notification : 15 jours après la date de l'arrêt. */
    public function getEcheanceNotification(): ?\DateTimeImmutable
    {
        return $this->dateArret
            ? \DateTimeImmutable::createFromInterface($this->dateArret)->setTime(0, 0)->modify('+' . NotificationArret::DELAI_JOURS . ' days')
            : null;
    }

    public function isNotificationEnRetard(?\DateTimeInterface $maintenant = null): bool
    {
        $echeance = $this->getEcheanceNotification();

        return $echeance !== null && $this->getNotificationsAFaire() !== [] && $echeance < ($maintenant ?? new \DateTimeImmutable());
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getCreatedBy(): ?User
    {
        return $this->CreatedBy;
    }

    public function setCreatedBy(?User $CreatedBy): self
    {
        $this->CreatedBy = $CreatedBy;

        return $this;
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

    public function getDateArret(): ?\DateTimeInterface
    {
        return $this->dateArret;
    }

    public function setDateArret(?\DateTimeInterface $dateArret): self
    {
        $this->dateArret = $dateArret;

        return $this;
    }

    public function getTitrage(): ?string
    {
        return $this->titrage;
    }

    public function setTitrage(?string $titrage): self
    {
        $this->titrage = $titrage;

        return $this;
    }

    public function getResume(): ?string
    {
        return $this->resume;
    }

    public function setResume(?string $resume): self
    {
        $this->resume = $resume;

        return $this;
    }

    public function getCommentaire(): ?string
    {
        return $this->commentaire;
    }

    public function setCommentaire(?string $commentaire): self
    {
        $this->commentaire = $commentaire;

        return $this;
    }

    public function getArret(): ?string
    {
        return $this->arret;
    }

    public function setArret(?string $arret): self
    {
        $this->arret = $arret;

        return $this;
    }

    public function getNumArret(): ?string
    {
        return $this->numArret;
    }

    public function setNumArret(?string $numArret): self
    {
        $this->numArret = $numArret;

        return $this;
    }

    public function getForclusion(): ?string
    {
        return $this->forclusion;
    }

    public function setForclusion(?string $forclusion): self
    {
        $this->forclusion = $forclusion;

        return $this;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(?string $type): self
    {
        $this->type = $type;

        return $this;
    }
}
