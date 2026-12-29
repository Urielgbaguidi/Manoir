<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Une categorie bloquee n'accepte ni demande ni validation. */
final class CategoryMustBeOpen extends BusinessRuleBroken
{
    protected $message = 'Cette catégorie est indisponible pour le moment.';
}
