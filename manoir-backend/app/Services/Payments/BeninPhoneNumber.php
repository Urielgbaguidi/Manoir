<?php

declare(strict_types=1);

namespace App\Services\Payments;

/** Numero de telephone attendu par les prestataires de paiement. */
final class BeninPhoneNumber
{
    /**
     * Numero beninois au format national a 10 chiffres (01XXXXXXXX), ou null.
     * Accepte l'ancien format a 8 chiffres et l'indicatif +229.
     */
    public static function national(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw) ?? '';

        if (str_starts_with($digits, '229') && strlen($digits) > 10) {
            $digits = substr($digits, 3);
        }

        if (strlen($digits) === 8) {
            $digits = '01'.$digits;
        }

        return preg_match('/^01\d{8}$/', $digits) === 1 ? $digits : null;
    }
}
