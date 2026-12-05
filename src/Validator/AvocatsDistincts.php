<?php

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Un même avocat ne figure qu'une fois parmi les conseils d'une partie : même fiche de l'annuaire,
 * ou même nom saisi librement (y compris un avocat de l'annuaire ressaisi à la main).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
class AvocatsDistincts extends Constraint
{
    public string $message = 'Me {{ avocat }} figure plusieurs fois dans la liste des avocats : retirez le doublon.';
}
