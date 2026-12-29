<?php

declare(strict_types=1);

namespace App\Exceptions;

/** L'appartement est libre sur toutes les nuits demandees. */
final class ApartmentMustBeFree extends BusinessRuleBroken
{
    /**
     * @param  array<int, int>|null  $alternatives  numeros libres de la meme categorie, si le client a choisi un appartement precis
     */
    public function __construct(
        string $message = 'Aucun appartement libre pour ces dates.',
        public readonly ?array $alternatives = null,
    ) {
        parent::__construct($message);
    }
}
