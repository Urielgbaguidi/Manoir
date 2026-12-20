<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Mail\PaymentReminder;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayExtension;
use App\Models\StayVoucher;
use App\Models\User;
use App\Services\Payments\PaymentService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Delai de paiement : passe l'heure limite, le client ne peut plus payer, meme
 * avec une fenetre restee ouverte. Un paiement envoye avant (PAIEMENT_EN_COURS)
 * retient les dates jusqu'a la reponse du prestataire.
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

    /** Paiement envoye par le client : ses dates sont retenues. */
    private function essaiEnvoye(?string $reference = null, ?StayExtension $extension = null): Payment
    {
        return app(PaymentService::class)->markSubmitted($this->essai($reference, $extension));
    }

    private function appartementLibre(): bool
    {
        return $this->room->fresh()->isAvailableForDates(
            now()->addDays(10)->toDateString(),
            now()->addDays(12)->toDateString()
        );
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
        $payment = $this->essaiEnvoye('fp-ref-1');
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
        $this->reponseFeexPay($this->essaiEnvoye('fp-ref-1'), 'FAILED');
        $this->travel(61)->minutes();

        $this->verifierLesDelais();

        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
    }

    public function test_envoyer_un_paiement_avant_l_heure_limite_passe_la_reservation_en_cours(): void
    {
        $payment = $this->essai();

        $this->actingAsJwt($this->client)
            ->postJson("/api/payments/{$payment->id}/submission")
            ->assertOk()
            ->assertJsonPath('reservation_status', 'PAIEMENT_EN_COURS');

        $this->assertNotNull($payment->fresh()->submittedAt());
    }

    public function test_un_paiement_ne_peut_plus_etre_envoye_apres_l_heure_limite(): void
    {
        $payment = $this->essai();
        $this->travel(61)->minutes();

        $this->actingAsJwt($this->client)
            ->postJson("/api/payments/{$payment->id}/submission")
            ->assertUnprocessable();

        $this->assertNull($payment->fresh()->submittedAt());
        $this->assertTrue($this->appartementLibre());
    }

    public function test_un_client_ne_peut_pas_envoyer_le_paiement_d_un_autre(): void
    {
        $payment = $this->essai();

        $this->actingAsJwt(User::factory()->create())
            ->postJson("/api/payments/{$payment->id}/submission")
            ->assertNotFound();

        $this->assertSame('VALIDEE_PAIEMENT_REQUIS', $this->reservation->fresh()->status);
    }

    public function test_les_dates_restent_bloquees_pendant_la_marge_puis_se_liberent_sans_confirmation(): void
    {
        $this->reponseFeexPay($this->essaiEnvoye('fp-ref-1'), 'PENDING');

        $this->travel(64)->minutes();
        $this->verifierLesDelais();
        $this->assertSame('PAIEMENT_EN_COURS', $this->reservation->fresh()->status);
        $this->assertFalse($this->appartementLibre());

        $this->travel(2)->minutes();
        $this->verifierLesDelais();
        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
        $this->assertTrue($this->appartementLibre());
    }

    public function test_un_autre_client_ne_peut_pas_prendre_les_dates_d_un_paiement_en_cours(): void
    {
        $payment = $this->essaiEnvoye();
        $rivale = $this->creerReservation(User::factory()->create(), 'EN_ATTENTE');
        // Une autre categorie entiere occupee : aucun appartement de repli.
        Room::where('type', $this->room->type)->whereKeyNot($this->room->id)->update(['status' => 'maintenance']);
        $this->travel(63)->minutes();

        $this->actingAsJwt(User::factory()->admin()->create())
            ->postJson("/api/admin/reservations/{$rivale->id}/approve")
            ->assertUnprocessable();

        $this->paiementRecu($payment);

        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame('EN_ATTENTE', $rivale->fresh()->status);
    }

    public function test_les_dates_ne_se_liberent_pas_tant_que_le_prestataire_n_a_pas_repondu(): void
    {
        $this->essaiEnvoye('fp-ref-1');
        Http::fake([self::STATUS_URL => Http::failedConnection()]);

        $this->travel(70)->minutes();
        $this->verifierLesDelais();
        $this->assertSame('PAIEMENT_EN_COURS', $this->reservation->fresh()->status);
        $this->assertFalse($this->appartementLibre());

        // Une panne qui dure ne bloque pas l'appartement indefiniment.
        $this->travel(21)->minutes();
        $this->verifierLesDelais();
        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
    }

    public function test_le_prestataire_de_retour_confirme_un_paiement_passe_pendant_sa_panne(): void
    {
        $payment = $this->essaiEnvoye('fp-ref-1');
        Http::fake([self::STATUS_URL => Http::sequence()
            ->pushFailedConnection()
            ->push([
                'reference' => 'fp-ref-1',
                'amount' => 30000,
                'status' => 'SUCCESSFUL',
                'callback_info' => ['manoir_payment' => $payment->transaction_id],
            ])]);

        $this->travel(70)->minutes();
        $this->verifierLesDelais();
        $this->travel(1)->minutes();
        $this->verifierLesDelais();

        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
    }

    public function test_consulter_le_site_ne_libere_jamais_un_paiement_en_cours(): void
    {
        $this->essaiEnvoye('fp-ref-1');
        $this->travel(66)->minutes();

        $this->actingAsJwt($this->client)->getJson('/api/reservations')->assertOk();
        $this->getJson("/api/reservations/{$this->reservation->id}")->assertOk();

        $this->assertSame('PAIEMENT_EN_COURS', $this->reservation->fresh()->status);
    }

    public function test_un_paiement_refuse_rend_la_reservation_payable_de_nouveau(): void
    {
        $payment = $this->essaiEnvoye('fp-ref-1');
        $this->reponseFeexPay($payment, 'FAILED');

        app(PaymentService::class)->refresh($payment);

        $this->assertSame('VALIDEE_PAIEMENT_REQUIS', $this->reservation->fresh()->status);
    }

    public function test_un_essai_refuse_n_arrete_pas_un_autre_paiement_encore_en_cours(): void
    {
        $this->essaiEnvoye();
        $refuse = $this->essaiEnvoye('fp-ref-2');
        $this->reponseFeexPay($refuse, 'FAILED');

        app(PaymentService::class)->refresh($refuse);

        $this->assertSame('PAIEMENT_EN_COURS', $this->reservation->fresh()->status);
    }

    public function test_un_envoi_sans_transaction_se_retire_mais_pas_une_transaction_connue(): void
    {
        $sansTransaction = $this->essaiEnvoye();
        $this->actingAsJwt($this->client)
            ->deleteJson("/api/payments/{$sansTransaction->id}/submission")
            ->assertOk()
            ->assertJsonPath('reservation_status', 'VALIDEE_PAIEMENT_REQUIS');

        $connue = $this->essaiEnvoye('fp-ref-1');
        $this->deleteJson("/api/payments/{$connue->id}/submission")
            ->assertOk()
            ->assertJsonPath('reservation_status', 'PAIEMENT_EN_COURS');
    }

    public function test_un_paiement_en_cours_empeche_l_annulation_et_le_refus(): void
    {
        $this->essaiEnvoye('fp-ref-1');
        $this->travel(62)->minutes();

        $this->actingAsJwt($this->client)
            ->postJson("/api/reservations/{$this->reservation->id}/cancel")
            ->assertUnprocessable();
        $this->actingAsJwt(User::factory()->admin()->create())
            ->postJson("/api/admin/reservations/{$this->reservation->id}/reject", ['admin_notes' => 'Travaux'])
            ->assertUnprocessable();

        $this->assertSame('PAIEMENT_EN_COURS', $this->reservation->fresh()->status);
    }

    public function test_la_tache_n_expire_pas_un_paiement_confirme_par_le_webhook_entre_temps(): void
    {
        $payment = $this->essaiEnvoye();
        $this->travel(66)->minutes();
        $lueParLaTache = Reservation::findOrFail($this->reservation->id);

        $this->paiementRecu($payment);

        $this->assertFalse($lueParLaTache->markExpired());
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
    }

    public function test_un_webhook_arrive_apres_la_liberation_ne_reprend_pas_les_dates(): void
    {
        $payment = $this->essaiEnvoye();
        $this->travel(66)->minutes();
        $this->verifierLesDelais();
        $rivale = $this->creerReservation(User::factory()->create(), 'SEJOUR_PAYE');

        $this->assertSame(Payment::STATUS_TO_REFUND, $this->paiementRecu($payment)->status);
        $this->assertSame('EXPIREE', $this->reservation->fresh()->status);
        $this->assertSame('SEJOUR_PAYE', $rivale->fresh()->status);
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
        $this->reponseFeexPay($this->essaiEnvoye('fp-ref-1', $extension), 'SUCCESSFUL');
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

    public function test_les_nuits_d_une_prolongation_restent_bloquees_pendant_le_paiement(): void
    {
        $extension = $this->prolongation();
        $this->reponseFeexPay($this->essaiEnvoye('fp-ref-1', $extension), 'PENDING');
        $libres = fn () => $this->room->fresh()->isAvailableForDates(
            $extension->previous_check_out->toDateString(),
            $extension->requested_check_out->toDateString()
        );

        $this->travel(63)->minutes();
        $this->verifierLesDelais();
        $this->assertSame(StayExtension::STATUS_PAYMENT_PROCESSING, $extension->fresh()->status);
        $this->assertFalse($libres());
        $this->actingAsJwt($this->client)->postJson("/api/extensions/{$extension->id}/cancel")->assertUnprocessable();

        $this->travel(3)->minutes();
        $this->verifierLesDelais();
        $this->assertSame(StayExtension::STATUS_EXPIRED, $extension->fresh()->status);
        $this->assertTrue($libres());
    }

    public function test_une_prolongation_payee_apres_la_cloture_du_jour_retient_ses_nuits(): void
    {
        $extension = $this->prolongation();
        $payment = $this->essaiEnvoye(null, $extension);
        // Le jour du depart initial, la tache planifiee cloture le sejour.
        $this->reservation->forceFill(['status' => 'LIBEREE', 'released_at' => now()])->save();

        $this->paiementRecu($payment);

        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertFalse($this->room->fresh()->isAvailableForDates(
            $extension->previous_check_out->toDateString(),
            $extension->requested_check_out->toDateString()
        ));
    }

    public function test_l_expiration_verrouille_dans_le_meme_ordre_que_le_webhook(): void
    {
        $extension = $this->prolongation();
        $verrous = [];
        DB::listen(function (QueryExecuted $query) use (&$verrous): void {
            if (str_contains($query->sql, 'for update')) {
                $verrous[] = Str::betweenFirst($query->sql, 'from `', '`');
            }
        });
        $this->travel(61)->minutes();

        $this->creerReservation($this->client, 'VALIDEE_PAIEMENT_REQUIS')
            ->forceFill(['payment_deadline' => now()->subMinute()])
            ->markExpired();
        $extension->markExpired();

        // Ordre inverse = interblocage MySQL avec un paiement confirme au meme instant.
        $this->assertSame(['rooms', 'reservations', 'reservations', 'stay_extensions'], $verrous);
    }

    public function test_un_dossier_en_erreur_n_empeche_pas_les_autres_d_expirer(): void
    {
        $this->reservation->update(['payment_deadline' => now()->subMinute()]);
        $autre = $this->creerReservation(User::factory()->create(), 'VALIDEE_PAIEMENT_REQUIS');
        $autre->update(['payment_deadline' => now()->subMinute()]);
        $enPanne = true;
        DB::listen(function (QueryExecuted $query) use (&$enPanne): void {
            if ($enPanne && str_contains($query->sql, 'for update')) {
                $enPanne = false;
                throw new \RuntimeException('Base indisponible.');
            }
        });

        $this->artisan('reservations:check-expirations')->assertSuccessful();

        $this->assertSame(['VALIDEE_PAIEMENT_REQUIS', 'EXPIREE'], [$this->reservation->fresh()->status, $autre->fresh()->status]);
    }

    public function test_la_relance_attend_la_reponse_d_un_paiement_qui_vient_de_partir(): void
    {
        $this->essaiEnvoye();
        $this->artisan('reservations:check-expirations');
        Mail::assertNotSent(PaymentReminder::class);

        $this->travel(6)->minutes();
        $this->artisan('reservations:check-expirations');
        Mail::assertSent(PaymentReminder::class);
    }
}
