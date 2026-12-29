<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Refus metier leve par une Action. Le message, en francais, est celui montre a
 * l'utilisateur ; l'appelant choisit la reponse (code HTTP, rapport...).
 */
abstract class BusinessRuleBroken extends RuntimeException {}
