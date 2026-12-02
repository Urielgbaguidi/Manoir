<?php

namespace Tests\Unit;

use App\Services\Payments\FrenchAmountInWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FrenchAmountInWordsTest extends TestCase
{
    /**
     * @return array<string, array{int, string}>
     */
    public static function amounts(): array
    {
        return [
            'zero' => [0, 'zéro'],
            'et un' => [21, 'vingt et un'],
            'soixante et onze' => [71, 'soixante et onze'],
            'soixante-dix-sept' => [77, 'soixante-dix-sept'],
            'quatre-vingts final' => [80, 'quatre-vingts'],
            'quatre-vingt-un' => [81, 'quatre-vingt-un'],
            'quatre-vingt-onze' => [91, 'quatre-vingt-onze'],
            'cent quatre-vingts' => [180, 'cent quatre-vingts'],
            'deux cents' => [200, 'deux cents'],
            'deux cent un' => [201, 'deux cent un'],
            'mille' => [1000, 'mille'],
            'trente mille' => [30000, 'trente mille'],
            'quatre-vingt-dix mille' => [90000, 'quatre-vingt-dix mille'],
            'quatre-vingt mille' => [80000, 'quatre-vingt mille'],
            'deux cent mille' => [200000, 'deux cent mille'],
            'million' => [1250500, 'un million deux cent cinquante mille cinq cents'],
            'millions' => [2000000, 'deux millions'],
            'deux cents millions' => [200000000, 'deux cents millions'],
        ];
    }

    #[DataProvider('amounts')]
    public function test_le_montant_est_ecrit_en_lettres(int $amount, string $expected): void
    {
        $this->assertSame($expected, FrenchAmountInWords::spell($amount));
    }

    public function test_la_formule_du_document_commence_par_une_majuscule(): void
    {
        $this->assertSame('Quatre-vingt-dix mille francs CFA', FrenchAmountInWords::francsCfa(90000));
    }
}
