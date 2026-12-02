<?php

namespace App\Services\Payments;

/**
 * Montant en toutes lettres, en francais (orthographe traditionnelle), pour
 * la ligne « Prix total en lettre » des documents PDF.
 *
 * Regles appliquees : « et » dans 21, 31... 71 ; « quatre-vingts » et
 * « cents » prennent un s seulement en fin de nombre ou devant million /
 * milliard (« deux cents », « deux cent mille ») ; « mille » est invariable.
 * L'extension PHP intl n'est pas requise.
 */
class FrenchAmountInWords
{
    private const UNITS = [
        'zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf',
        'dix', 'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize',
    ];

    private const TENS = [2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante'];

    /**
     * « Quatre-vingt-dix mille francs CFA ».
     */
    public static function francsCfa(int $amount): string
    {
        $words = self::spell($amount);

        return mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1).' francs CFA';
    }

    public static function spell(int $number): string
    {
        if ($number === 0) {
            return self::UNITS[0];
        }

        if ($number < 0) {
            return 'moins '.self::spell(-$number);
        }

        $parts = [];

        foreach ([[1_000_000_000, 'milliard'], [1_000_000, 'million']] as [$size, $noun]) {
            $count = intdiv($number, $size);
            $number %= $size;

            if ($count > 0) {
                $parts[] = self::belowThousand($count, true).' '.$noun.($count > 1 ? 's' : '');
            }
        }

        $thousands = intdiv($number, 1000);
        $rest = $number % 1000;

        if ($thousands === 1) {
            $parts[] = 'mille';
        } elseif ($thousands > 1) {
            // « cent » et « vingt » restent invariables devant « mille ».
            $parts[] = self::belowThousand($thousands, false).' mille';
        }

        if ($rest > 0) {
            $parts[] = self::belowThousand($rest, true);
        }

        return implode(' ', $parts);
    }

    /**
     * @param  bool  $canBePlural  « cents » / « quatre-vingts » autorises (fin de nombre).
     */
    private static function belowThousand(int $number, bool $canBePlural): string
    {
        $hundreds = intdiv($number, 100);
        $rest = $number % 100;
        $parts = [];

        if ($hundreds === 1) {
            $parts[] = 'cent';
        } elseif ($hundreds > 1) {
            $parts[] = self::UNITS[$hundreds].' cent'.($rest === 0 && $canBePlural ? 's' : '');
        }

        if ($rest > 0) {
            $parts[] = self::belowHundred($rest, $canBePlural);
        }

        return implode(' ', $parts);
    }

    private static function belowHundred(int $number, bool $canBePlural): string
    {
        if ($number < 17) {
            return self::UNITS[$number];
        }

        if ($number < 20) {
            return 'dix-'.self::UNITS[$number - 10];
        }

        $tens = intdiv($number, 10);
        $unit = $number % 10;

        return match (true) {
            $tens <= 6 => match ($unit) {
                0 => self::TENS[$tens],
                1 => self::TENS[$tens].' et un',
                default => self::TENS[$tens].'-'.self::UNITS[$unit],
            },
            $tens === 7 => $unit === 1 ? 'soixante et onze' : 'soixante-'.self::belowHundred(10 + $unit, $canBePlural),
            $tens === 8 => $unit === 0 ? 'quatre-vingt'.($canBePlural ? 's' : '') : 'quatre-vingt-'.self::UNITS[$unit],
            default => 'quatre-vingt-'.self::belowHundred(10 + $unit, $canBePlural),
        };
    }
}
