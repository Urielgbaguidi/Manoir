<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Le site ne lit et n'ecrit que dans un agenda partage avec lui. */
final class CalendarMustBeShared extends RuntimeException
{
    protected $message = 'Agenda introuvable : vérifier son ID et le partager avec le compte de service.';
}
