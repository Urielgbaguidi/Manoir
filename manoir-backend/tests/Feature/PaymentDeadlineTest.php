<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayExtension;
use App\Models\StayVoucher;
use App\Models\User;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Delai de paiement : passe l'heure limite, le client ne peut plus payer, meme
 * avec une fenetre restee ouverte. Seul un paiement deja envoye, dont la
 * confirmation arrive dans les minutes qui suivent, confirme encore le sejour.
 */
class PaymentDeadlineTest extends TestCase
{
    use RefreshDatabase;

    private const STATUS_URL = 'https://api-v2.feexpay.me/api/transactions/public/single/status/*';

    private Room $room;

    private User $client;

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        $this->withoutDefer();
        config([
            'feexpay.mode' => 'LIVE',
            'feexpay.base_url' => 'https://api-v2.feexpay.me',
            'mail.admin_notification_address' => 'equipe@example.com',
        ]);

        $this->room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create(['email' => 'awa@example.com']);
        $this->reservation = $this->creerReservation($this->client, 'VALIDEE_PAIEMENT_REQUIS');
    }

    private function creerReservation(User $user, string $status): Reservation
    {
        return Reservation::create([
            'user_id' => $user->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'guests' => 1,
            'total_price' => 30000,
            'stay_amount' => 30000,
            'deposit_amount' => 0,
            'status' => $status,
            'approved_at' => now(),
            'payment_deadline' => now()->addHour(),
        ]);
    }

    private function essai(?string $reference = null, ?StayExtension $extension = null): Payment
    {
        return Payment::create([
            'reservation_id' => $this->reservation->id,
            'stay_extension_id' => $extension?->id,
            'payment_method' => 'widget',
            'provider' => 'feexpay',
            'transaction_id' => 'MANOIR'.Str::upper(Str::random(12)),
            'idempotency_key' => (string) Str::uuid(),
            'provider_reference' => $reference,
            'payment_type' => $extension ? Payment::TYPE_EXTENSION : Payment::TYPE_STAY,
            'status' => Payment::STATUS_PENDING,
            'amount' => 30000,
        ]);
    }

    private function prolongation(): StayExtension
    {
        $this->reservation->forceFill(['status' => 'SEJOUR_PAYE'])->save();

        return StayExtension::create([
            'reservation_id' => $this->reservation->id,
            'user_id' => $this->client->id,
            'previous_check_out' => now()->addDays(12)->toDateString(),
            'requested_check_out' => now()->addDays(14)->toDateString(),
            'nights' => 2,
            'price_per_night' => 15000,
            'amount' => 30000,
            'status' => StayExtension::STATUS_AWAITING_PAYMENT,
            'payment_deadline' => now()->addHour(),
        ]);
    }

    private function reponseFeexPay(Payment $payment, string $status): void
    {
        Http::fake([self::STATUS_URL => Http::response([
            'reference' => $payment->provider_reference,
            'amount' => 30000,
            'status' => $status,
            'callback_info' => ['manoir_payment' => $payment->transaction_id],
        ])]);
    }

    /** Le prestataire signale un paiement reussi (webhook). */
    private function paiementRecu(Payment $payment): Payment
    {
        return app(PaymentService::class)->handleProviderNotification('fp-ref-tardive', 'SUCCESSFUL', [
            'amount' => 30000,
            'callback_info' => ['manoir_payment' => $payment->transaction_id],
        ]);
    }

    private function verifierLesDelais(): void
    {
        $this->artisan('reservations:check-expirations')->assertSuccessful();
    }

    public function test_une_fenetre_de_paiement_restee_ouverte_ne_prolonge_pas_le_delai(): void
    {
        $this->travel(59)->minutes();
        $this->essai();
        $this->travel(2)->minutes();

        $this->verifierLesDelais();

        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
    }

    public function test_apres_le_delai_le_client_ne_peut_plus_ouvrir_de_paiement(): void
    {
        $this->travel(61)->minutes();

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$this->reservation->id}/payments")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Le délai de paiement a expiré. Faites une nouvelle demande.');

        $this->assertSame(0, Payment::count());
    }

    public function test_connexion_coupee_le_site_demande_au_prestataire_et_confirme_le_sejour_paye(): void
    {
        $payment = $this->essai('fp-ref-1');
        $this->reponseFeexPay($payment, 'SUCCESSFUL');
        $this->travel(61)->minutes();

        $this->verifierLesDelais();

        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame(Payment::STATUS_SUCCESS, $payment->fresh()->status);
        $this->assertSame(1, StayVoucher::count());
        $this->assertDatabaseMissing('notifications', ['type' => 'reservation_expired']);
    }

    public function test_un_paiement_envoye_et_refuse_par_le_prestataire_laisse_la_reservation_expirer(): void
    {
        $this->reponseFeexPay($this->essai('fp-ref-1'), 'FAILED');
        $this->travel(61)->minutes();

        $this->verifierLesDelais();

        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
    }

    public function test_un_paiement_envoye_mais_jamais_confirme_ne_retient_la_reservation_que_cinq_minutes(): void
    {
        $this->reponseFeexPay($this->essai('fp-ref-1'), 'PENDING');

        $this->travel(62)->minutes();
        $this->verifierLesDelais();
        $this->assertSame('VALIDEE_PAIEMENT_REQUIS', $this->reservation->fresh()->status);

        $this->travel(4)->minutes();
        $this->verifierLesDelais();
        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
    }

    public function test_un_prestataire_injoignable_n_arrete_pas_la_verification(): void
    {
        $this->essai('fp-ref-1');
        Http::fake([self::STATUS_URL => Http::failedConnection()]);
        $this->travel(66)->minutes();

        $this->verifierLesDelais();

        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
    }

    public function test_une_confirmation_arrivee_juste_apres_le_delai_confirme_le_sejour(): void
    {
        $payment = $this->essai();
        $this->travel(62)->minutes();
        $this->verifierLesDelais();
        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);

        $this->paiementRecu($payment);

        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
    }

    public function test_un_paiement_hors_delai_ne_confirme_rien_et_l_administration_doit_rembourser(): void
    {
        $payment = $this->essai();
        $this->travel(90)->minutes();
        $this->verifierLesDelais();

        $recu = $this->paiementRecu($payment);

        $this->assertSame(Payment::STATUS_TO_REFUND, $recu->status);
        $this->assertNotNull($recu->paid_at);
        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
        $this->assertNull($this->reservation->fresh()->stay_paid_at);
        $this->assertSame(0, StayVoucher::count());
        $this->assertDatabaseMissing('notifications', ['type' => 'stay_paid']);

        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('equipe@example.com')
            && str_contains($mail->mailSubject, 'à rembourser')
            && $mail->highlight['value'] === '30 000 FCFA'
            && $mail->details['Référence de paiement'] === 'fp-ref-tardive');
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('awa@example.com')
            && str_contains($mail->mailSubject, 'n\'est pas confirmé'));

        $this->actingAsJwt($this->client)
            ->getJson("/api/payments/{$payment->id}/status")
            ->assertOk()
            ->assertJsonPath('payment.status', 'to_refund')
            ->assertJsonPath('voucher', null);
    }

    public function test_un_paiement_hors_delai_ne_reprend_pas_un_appartement_deja_reloue(): void
    {
        $payment = $this->essai();
        $this->travel(62)->minutes();
        $this->verifierLesDelais();
        $this->creerReservation(User::factory()->create(), 'SEJOUR_PAYE');

        $this->assertSame(Payment::STATUS_TO_REFUND, $this->paiementRecu($payment)->status);
        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
    }

    #[TestWith(['ANNULEE'])]
    #[TestWith(['REFUSEE'])]
    #[TestWith(['SEJOUR_PAYE'])]
    public function test_un_paiement_recu_pour_une_reservation_close_ou_deja_payee_est_a_rembourser(string $status): void
    {
        $payment = $this->essai();
        $this->reservation->forceFill(['status' => $status])->save();

        $this->assertSame(Payment::STATUS_TO_REFUND, $this->paiementRecu($payment)->status);
        $this->assertSame($status, $this->reservation->fresh()->status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_webhook_repete_hors_delai_ne_previent_qu_une_fois(): void
    {
        $payment = $this->essai();
        $this->travel(90)->minutes();
        $this->verifierLesDelais();

        $this->paiementRecu($payment);
        $this->paiementRecu($payment);

        Mail::assertSentCount(2);
    }

    public function test_un_paiement_a_rembourser_n_entre_pas_dans_les_recettes(): void
    {
        $payment = $this->essai();
        $this->travel(90)->minutes();
        $this->paiementRecu($payment);

        $this->actingAsJwt(User::factory()->admin()->create())
            ->getJson('/api/admin/stats')
            ->assertOk()
            ->assertJsonPath('stats.total_revenue', 0);

        $this->getJson('/api/admin/payments?status[]=TO_REFUND')
            ->assertOk()
            ->assertJsonPath('data.0.id', $payment->id);
    }

    public function test_une_prolongation_payee_dans_le_delai_malgre_une_coupure_est_confirmee(): void
    {
        $extension = $this->prolongation();
        $this->reponseFeexPay($this->essai('fp-ref-1', $extension), 'SUCCESSFUL');
        $this->travel(61)->minutes();

        $this->verifierLesDelais();

        $this->assertSame(StayExtension::STATUS_PAID, $extension->fresh()->status);
        $this->assertTrue($this->reservation->fresh()->check_out->isSameDay($extension->requested_check_out));
    }

    public function test_une_prolongation_payee_hors_delai_ne_prolonge_pas_le_sejour(): void
    {
        $extension = $this->prolongation();
        $payment = $this->essai(null, $extension);
        $depart = $this->reservation->fresh()->check_out;
        $this->travel(90)->minutes();
        $this->verifierLesDelais();

        $this->assertSame(Payment::STATUS_TO_REFUND, $this->paiementRecu($payment)->status);
        $this->assertSame(StayExtension::STATUS_EXPIRED, $extension->fresh()->status);
        $this->assertTrue($this->reservation->fresh()->check_out->isSameDay($depart));
        $this->assertSame(0, StayVoucher::count());
    }
}
