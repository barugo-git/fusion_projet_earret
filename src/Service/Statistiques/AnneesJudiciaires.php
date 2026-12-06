<?php

namespace App\Service\Statistiques;

use App\Repository\AnneeJudiciaireRepository;

/**
 * Périodes proposées aux tableaux de bord. Une année judiciaire va d'une rentrée solennelle à la veille de la
 * suivante ; la dernière enregistrée dure un an. Sans aucune rentrée enregistrée, on retombe sur l'année civile.
 */
class AnneesJudiciaires
{
    public function __construct(private readonly AnneeJudiciaireRepository $annees)
    {
    }

    /** @return Periode[] de la plus récente à la plus ancienne */
    public function periodes(): array
    {
        $rentrees = array_map(fn ($a) => $a->getDateRentree(), $this->annees->toutes());
        if ($rentrees === []) {
            $annee = (int) date('Y');

            return array_map(fn (int $a) => new Periode(
                (string) $a,
                'Année ' . $a,
                new \DateTimeImmutable($a . '-01-01'),
                new \DateTimeImmutable(($a + 1) . '-01-01'),
                false,
            ), [$annee, $annee - 1, $annee - 2]);
        }

        $periodes = [];
        $suivante = null;
        foreach ($rentrees as $debut) {
            $fin = $suivante ?? $debut->modify('+1 year');
            $libelle = $debut->format('Y') . '-' . ((int) $debut->format('Y') + 1);
            $periodes[] = new Periode($libelle, 'Année judiciaire ' . $libelle, $debut, $fin, true);
            $suivante = $debut;
        }

        return $periodes;
    }

    /** La période demandée, sinon celle qui contient aujourd'hui, sinon la plus récente. */
    public function choisir(?string $cle): Periode
    {
        $periodes = $this->periodes();
        foreach ($periodes as $p) {
            if ($cle !== null && $p->cle === $cle) {
                return $p;
            }
        }
        foreach ($periodes as $p) {
            if ($p->estEnCours()) {
                return $p;
            }
        }

        return $periodes[0];
    }
}
