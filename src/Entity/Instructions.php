<?php

namespace App\Entity;

use App\Repository\InstructionsRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7 as Uuid;

#[ORM\Entity(repositoryClass: InstructionsRepository::class)]
class Instructions
{
    /** Libellés des mesures que la plateforme reconnaît (table instructions, paramétrage). */
    public const PAIEMENT_CONSIGNATION = 'Paiement de consignation';
    public const MEMOIRE_AMPLIATIF = 'Production de mémoire ampliatif';
    /**
     * Mémoire en défense : deux mois en matière civile, commerciale et sociale (art. 933 al. 2 du code de procédure
     * civile, commerciale, sociale, administrative et des comptes), un mois en matière pénale (loi n° 2004-20,
     * art. 12 et 13). Délais par défaut, en mois du calendrier, quand la plateforme crée l'instruction ; modifiables
     * ensuite.
     */
    public const MEMOIRE_EN_DEFENSE = 'Production de mémoire en défense';
    public const MEMOIRE_EN_DEFENSE_PENAL = 'Production de mémoire en défense (matière pénale)';
    public const DELAI_MEMOIRE_EN_DEFENSE = 2;
    public const DELAI_MEMOIRE_EN_DEFENSE_PENAL = 1;
    /**
     * Mise en demeure du défendeur qui n'a pas produit son mémoire en défense dans le délai : prescrite par le
     * rapporteur s'il le juge utile (le greffe « peut » l'adresser avant de poursuivre l'instruction), 30 jours.
     */
    public const MISE_EN_DEMEURE_DEFENSE = 'Mise en demeure pour production de mémoire en défense';

    public const UNITE_JOURS = 'jours';
    public const UNITE_MOIS = 'mois';
    public const COMMUNICATION_CONCLUSIONS = 'Communication des conclusions du Parquet général aux parties pour observations';

    /**
     * La plateforme retrouve ces mesures par leur libellé pour les enchaîner : leur libellé ne se modifie pas et
     * elles ne se suppriment pas. Leur délai et leur activation restent modifiables.
     */
    private const SYSTEME = [
        self::PAIEMENT_CONSIGNATION,
        self::MEMOIRE_AMPLIATIF,
        self::MEMOIRE_EN_DEFENSE,
        self::MEMOIRE_EN_DEFENSE_PENAL,
        self::MISE_EN_DEMEURE_DEFENSE,
        self::COMMUNICATION_CONCLUSIONS,
    ];

    public function isSysteme(): bool
    {
        return in_array($this->libelle, self::SYSTEME, true);
    }

    /**
     * Mesure qui attend le mémoire en défense : sa production (toutes matières) ou la mise en demeure de le produire.
     * Le dépôt du mémoire les termine toutes ; échues, elles ne retiennent pas la clôture de l'instruction.
     */
    public function attendLeMemoireEnDefense(): bool
    {
        return in_array($this->libelle, [self::MEMOIRE_EN_DEFENSE, self::MEMOIRE_EN_DEFENSE_PENAL, self::MISE_EN_DEMEURE_DEFENSE], true);
    }

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $libelle = null;

    #[ORM\Column(nullable: true)]
    private ?int $delais = null;

    /** Unité du délai : jours, ou mois du calendrier (de quantième à quantième). */
    #[ORM\Column(length: 5, options: ['default' => self::UNITE_JOURS])]
    private string $uniteDelai = self::UNITE_JOURS;

    #[ORM\Column(nullable: true)]
    private ?bool $active = true;

    /**
     * @var Collection<int, MesuresInstructions>
     */
    #[ORM\OneToMany(mappedBy: 'instruction', targetEntity: MesuresInstructions::class)]
    private Collection $mesuresInstructions;

    public function __construct()
    {
        $this->mesuresInstructions = new ArrayCollection();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getLibelle(): ?string
    {
        return $this->libelle;
    }

    public function setLibelle(?string $libelle): static
    {
        $this->libelle = $libelle;

        return $this;
    }

    public function getDelais(): ?int
    {
        return $this->delais;
    }

    public function setDelais(?int $delais): static
    {
        $this->delais = $delais;

        return $this;
    }

    public function getUniteDelai(): string
    {
        return $this->uniteDelai;
    }

    public function setUniteDelai(string $uniteDelai): static
    {
        $this->uniteDelai = in_array($uniteDelai, [self::UNITE_JOURS, self::UNITE_MOIS], true) ? $uniteDelai : self::UNITE_JOURS;

        return $this;
    }

    /** Le délai en toutes lettres : « 2 mois », « 15 jours », « 1 jour » ; chaîne vide sans délai. */
    public function getDelaiLibelle(): string
    {
        if ($this->delais === null) {
            return '';
        }
        if ($this->uniteDelai === self::UNITE_MOIS) {
            return $this->delais . ' mois';
        }

        return $this->delais . ($this->delais > 1 ? ' jours' : ' jour');
    }

    /**
     * Fin du délai qui court à partir de $debut. Un délai en mois expire le même quantième du mois d'arrivée, ou le
     * dernier jour de ce mois s'il n'a pas ce quantième (31 janvier + 1 mois = 28 ou 29 février).
     */
    public function echeance(\DateTimeInterface $debut): \DateTime
    {
        $fin = \DateTime::createFromInterface($debut);
        $nombre = (int) $this->delais;
        if ($this->uniteDelai !== self::UNITE_MOIS) {
            return $fin->modify('+' . $nombre . ' days');
        }

        $quantieme = (int) $fin->format('j');
        $fin->modify('first day of this month')->modify('+' . $nombre . ' months');

        return $fin->setDate((int) $fin->format('Y'), (int) $fin->format('n'), min($quantieme, (int) $fin->format('t')));
    }

    public function isActive(): ?bool
    {
        return $this->active;
    }

    public function setActive(?bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    /**
     * @return Collection<int, MesuresInstructions>
     */
    public function getMesuresInstructions(): Collection
    {
        return $this->mesuresInstructions;
    }

    public function addMesuresInstruction(MesuresInstructions $mesuresInstruction): static
    {
        if (!$this->mesuresInstructions->contains($mesuresInstruction)) {
            $this->mesuresInstructions->add($mesuresInstruction);
            $mesuresInstruction->setInstruction($this);
        }

        return $this;
    }

    public function removeMesuresInstruction(MesuresInstructions $mesuresInstruction): static
    {
        if ($this->mesuresInstructions->removeElement($mesuresInstruction)) {
            // set the owning side to null (unless already changed)
            if ($mesuresInstruction->getInstruction() === $this) {
                $mesuresInstruction->setInstruction(null);
            }
        }

        return $this;
    }

    public function getLibelleInstruction(): ?string
    {
        return $this->libelle . "  " . $this->getDelais() . " jours";
    }

    public function __toString(): string
    {
        // TODO: Implement __toString() method.
        return $this->libelle;
    }
}
