<?php

namespace Tests\Fixtures;

use App\Contracts\Services\PaymentProviders;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/** Un sejour de 30 000 FCFA valide par l'equipe, que son client doit payer. */
trait PaysAStay
{
    private User $client;

    private Reservation $reservation;

    private function creerSejourAPayer(): void
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create([
            'name' => 'Awa Kone Diallo',
            'email' => 'awa@example.com',
            'phone' => '+2290197000000',
        ]);
        $this->reservation = Reservation::create([
            'user_id' => $this->client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'guests' => 1,
            'total_price' => 30000,
            'stay_amount' => 30000,
            'deposit_amount' => 0,
            'status' => 'VALIDEE_PAIEMENT_REQUIS',
            'approved_at' => now(),
            'payment_deadline' => now()->addHours(12),
        ]);
    }

    /** Le premier prestataire recoit les nouveaux paiements. */
    private function utiliser(FakePaymentProvider ...$providers): FakePaymentProvider
    {
        $this->app->instance(PaymentProviders::class, new FakePaymentProviders(...$providers));

        return $providers[0];
    }

    private function preparer(): TestResponse
    {
        return $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$this->reservation->id}/payments");
    }

    /**
     * @param  array<string, string>  $body
     */
    private function verifier(int $paymentId, array $body = []): TestResponse
    {
        return $this->actingAsJwt($this->client)->postJson("/api/payments/{$paymentId}/verify", $body);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function webhook(string $provider, string $transaction, array $overrides = [], string $signature = 'valide', string $hote = 'localhost'): TestResponse
    {
        return $this->postJson(
            "https://{$hote}/api/webhooks/{$provider}",
            FakePaymentProvider::notification($transaction, $overrides),
            ['x-signature' => $signature]
        );
    }

    private function notreReference(): string
    {
        return Payment::latest('id')->firstOrFail()->transaction_id;
    }
}
