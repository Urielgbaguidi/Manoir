<?php

declare(strict_types=1);

namespace App\Services\WhatsAppMessengers;

use App\Contracts\Services\WhatsAppMessenger;

/** Tests automatiques : aucun message ne part. */
final readonly class NullWhatsAppMessenger implements WhatsAppMessenger
{
    public function sendTemplate(string $phone, string $template, array $values): bool
    {
        return false;
    }
}
