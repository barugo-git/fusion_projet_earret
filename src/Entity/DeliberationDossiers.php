<?php

namespace App\Entity;

use App\Repository\DeliberationDossiersRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7 as Uuid;

/**
 * Mise en délibéré d'un dossier à l'audience (manuel 4.1.2, 4.3 : audience → délibéré → arrêt).
 * « datetime » : date de l'audience où l'affaire est mise en délibéré ; « prononcePrevuLe » : date annoncée du
 * prononcé de l'arrêt. Une prorogation du délibéré est une nouvelle mise en délibéré : la plus récente fait foi.
 */
#[ORM\Entity(repositoryClass: DeliberationDossiersRepository::class)]
class DeliberationDossiers
{
    /** Délai de dépôt de la minute après le prononcé (manuel 4.1.2, 4.3 : « 7 jours après le prononcé »). */
    public const DELAI_MINUTE_JOURS = 7;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(targetEntity: Dossier::class, inversedBy: 'deliberation')]
    private $dossier;

    #[ORM\Column(type: 'text')]
    private $avisDeliberation;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private $datetime;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $prononcePrevuLe = null;

    public function getPrononcePrevuLe(): ?\DateTimeImmutable
    {
        return $this->prononcePrevuLe;
    }

    public function setPrononcePrevuLe(?\DateTimeImmutable $prononcePrevuLe): self
    {
        $this->prononcePrevuLe = $prononcePrevuLe;

        return $this;
    }

    /**
     * Fin du délai de dépôt de la minute, si l'arrêt est prononcé à la date annoncée : la minute déposée le 7e jour
     * après le prononcé est dans le délai ; le retard commence le lendemain à 0 h.
     */
    public function getEcheanceMinute(): ?\DateTimeImmutable
    {
        return $this->prononcePrevuLe?->setTime(0, 0)->modify('+' . (self::DELAI_MINUTE_JOURS + 1) . ' days');
    }

    public function getId(): ?Uuid
    {
        return $this->id;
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

    public function getAvisDeliberation(): ?string
    {
        return $this->avisDeliberation;
    }

    public function setAvisDeliberation(string $avisDeliberation): self
    {
        $this->avisDeliberation = $avisDeliberation;

        return $this;
    }

    public function getDatetime(): ?\DateTimeInterface
    {
        return $this->datetime;
    }

    public function setDatetime(?\DateTimeInterface $datetime): self
    {
        $this->datetime = $datetime;

        return $this;
    }
}
