<?php

namespace App\Services\Payments;

/**
 * Moyen de paiement reellement utilise (operateur Mobile Money ou carte),
 * ramene a un code court et stable stocke dans `payments.channel`.
 *
 * Les reseaux arrivent sous des libelles variables (`MTN`, `mtn-benin`,
 * `CELTIIS`...) et la carte sous `card` / `visa`... : seul l'operateur est
 * conserve. Toute valeur inconnue est ignoree (aucun texte libre n'est stocke).
 */
final class PaymentChannel
{
    /** @var array<string, string> prefixe du prestataire => code stocke */
    private const OPERATORS = [
        // Seul moyen de paiement du sandbox FedaPay : aucun operateur reel.
        'momo_test' => 'momo_test',
        // Passerelle d'essai du sandbox Moneroo : idem.
        'moneroo_payment_demo' => 'moneroo_test',
        'mtn' => 'mtn',
        'moov' => 'moov',
        'celtiis' => 'celtiis',
        'sbin' => 'celtiis',
        'orange' => 'orange',
        'wave' => 'wave',
        'togocom' => 'togocom',
        'togocel' => 'togocom',
        'yas' => 'togocom',
        'mixx' => 'togocom',
        'free' => 'free',
        'bmo' => 'bmo',
        'coris' => 'coris',
        'airtel' => 'airtel',
        'vodafone' => 'vodafone',
        'card' => 'card',
        'carte' => 'card',
        'visa' => 'card',
        'mastercard' => 'card',
        'crypto' => 'crypto',
    ];

    public static function normalize(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $value = strtolower(trim($raw));

        foreach (self::OPERATORS as $prefix => $code) {
            if (str_starts_with($value, $prefix)) {
                return $code;
            }
        }

        return null;
    }
}
