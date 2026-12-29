<?php

declare(strict_types=1);

namespace App\Exceptions;

/** La demande vise une categorie connue. */
final class CategoryMustExist extends BusinessRuleBroken
{
    protected $message = 'Catégorie introuvable pour cette demande.';
}
