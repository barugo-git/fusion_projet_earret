<?php

namespace App\Service\Statistiques;

/** Période de référence d'un tableau de bord : [debut, fin[. */
final class Periode
{
    public function __construct(
        public readonly string $cle,
        public readonly string $libelle,
        public readonly \DateTimeImmutable $debut,
        public readonly \DateTimeImmutable $fin,
        /** false quand aucune rentrée solennelle n'est enregistrée : la période est alors l'année civile. */
        public readonly bool $anneeJudiciaire,
    ) {
    }

    public function estEnCours(?\DateTimeImmutable $maintenant = null): bool
    {
        $maintenant ??= new \DateTimeImmutable();

        return $maintenant >= $this->debut && $maintenant < $this->fin;
    }

    /** Date à laquelle on photographie le stock : maintenant pour l'année en cours, sinon la fin de l'année. */
    public function dateDeReference(): \DateTimeImmutable
    {
        return $this->estEnCours() ? new \DateTimeImmutable() : $this->fin;
    }

    public function contient(?\DateTimeInterface $date): bool
    {
        return $date !== null && $date >= $this->debut && $date < $this->fin;
    }

    /** @return array<string, string> mois de la période : 'Y-m' => libellé court (« oct. 2026 ») */
    public function mois(): array
    {
        $formateur = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, null, null, 'MMM yyyy');
        $mois = [];
        for ($m = $this->debut->modify('first day of this month'); $m < $this->fin; $m = $m->modify('+1 month')) {
            $mois[$m->format('Y-m')] = $formateur->format($m);
        }

        return $mois;
    }
}
