<?php

namespace App\Validator;

use App\Entity\ConseillerPartie;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class AvocatsDistinctsValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof AvocatsDistincts) {
            throw new UnexpectedTypeException($constraint, AvocatsDistincts::class);
        }
        if (!is_iterable($value)) {
            return;
        }

        $fiches = [];
        $noms = [];
        foreach ($value as $conseiller) {
            if (!$conseiller instanceof ConseillerPartie) {
                continue;
            }
            $nom = self::normaliser($conseiller->getNomAvocat() . ' ' . $conseiller->getPrenomAvocat());
            $fiche = $conseiller->getAvocatBarreau()?->getId();
            $cleFiche = $fiche ? (string) $fiche : null;

            $doublon = $cleFiche !== null && isset($fiches[$cleFiche]);
            if (!$doublon && $nom !== '' && array_key_exists($nom, $noms)) {
                // Deux fiches différentes de l'annuaire peuvent être homonymes : seul l'identifiant les départage.
                $homonymes = $cleFiche !== null && $noms[$nom] !== null && $noms[$nom] !== $cleFiche;
                $doublon = !$homonymes;
            }

            if ($doublon) {
                $this->context->buildViolation($constraint->message)
                    ->setParameter('{{ avocat }}', trim($conseiller->getNomAvocat() . ' ' . $conseiller->getPrenomAvocat()))
                    ->addViolation();

                return;
            }

            if ($cleFiche) {
                $fiches[$cleFiche] = true;
            }
            if ($nom !== '') {
                $noms[$nom] = $cleFiche;
            }
        }
    }

    private static function normaliser(string $texte): string
    {
        $texte = preg_replace('/^\s*(me|maître|maitre)\.?\s+/iu', '', $texte);
        $ascii = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $texte);

        return trim(preg_replace('/\s+/', ' ', (string) $ascii));
    }
}
