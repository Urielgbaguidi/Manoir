<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\FeexPayWebhookDelivery;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Webhook FeexPay : signature HMAC, deduplication et application du statut.
 *
 * Le webhook peut arriver avant le retour du navigateur (carte notamment) :
 * le paiement est alors retrouve par `callback_info`, qui porte notre
 * `transaction_id`.
 */
class FeexPayWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'fxp_whsec_phpunit';

    private User $client;

    private Reservation $reservation;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();

        config([
            'feexpay.webhook_secret' => self::SECRET,
            'feexpay.webhook_tolerance' => 300,
        ]);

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
        $this->payment = Payment::create([
            'reservation_id' => $this->reservation->id,
            'payment_method' => 'widget',
            'provider' => 'feexpay',
            'transaction_id' => 'MANOIR'.$this->reservation->id.'WEBHOOK1234',
            'idempotency_key' => (string) Str::uuid(),
            'payment_type' => Payment::TYPE_STAY,
            'status' => Payment::STATUS_PENDING,
            'amount' => 30000,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'reference' => 'fp-ref-webhook',
            'order_id' => 'fp-ref-webhook',
            'status' => 'SUCCESSFUL',
            'amount' => 30000,
            'callback_info' => json_encode(['manoir_payment' => $this->payment->transaction_id]),
            'reason' => '',
            'description' => 'Paiement par carte bancaire VISA',
            'reseau' => '',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     */
    private function sendWebhook(array $payload, array $options = []): TestResponse
    {
        $secret = (string) ($options['secret'] ?? self::SECRET);
        $timestamp = (int) ($options['timestamp'] ?? time());
        $deliveryId = (string) ($options['delivery_id'] ?? Str::uuid());
        $event = (string) ($options['event'] ?? 'transaction.successful');
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = hash_hmac('sha256', $timestamp.'.'.$deliveryId.'.'.$rawBody, $secret);

        return $this->call('POST', '/api/webhooks/feexpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_FEEXPAY_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_FEEXPAY_DELIVERY_ID' => $deliveryId,
            'HTTP_X_FEEXPAY_EVENT' => $event,
            'HTTP_X_FEEXPAY_SIGNATURE' => (string) ($options['signature'] ?? 'v1='.$signature),
        ], $rawBody);
    }

    public function test_la_signature_correspond_au_vecteur_de_test_de_la_documentation(): void
    {
        $secret = 'fxp_whsec_test_9vQ2kXr7LmN4pT8wZ1yB6cD3fH5jK0sA';
        $timestamp = '1762790400';
        $deliveryId = '9b2f6c1e-4d7a-4b8e-a1c3-5e6f7a8b9c0d';
        $body = '{"reference":"1e636dff-6b81-499e-bf8b-64b4a07a02a8","status":"SUCCESSFUL","amount":250}';

        $this->assertSame(
            'eea4da5dab69a92b2daf07af713c0a474b7bcc1fdaf5b4bea38ff22b63300664',
            hash_hmac('sha256', $timestamp.'.'.$deliveryId.'.'.$body, $secret),
        );
    }

    public function test_un_webhook_signe_confirme_le_paiement_et_rattache_la_reference(): void
    {
        $this->assertNull($this->payment->provider_reference);

        $this->sendWebhook($this->payload())
            ->assertOk()
            ->assertJsonPath('received', true)
            ->assertJsonPath('payment_id', $this->payment->id);

        $this->payment->refresh();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->status);
        $this->assertSame('SUCCESSFUL', $this->payment->provider_status);
        $this->assertSame('fp-ref-webhook', $this->payment->provider_reference);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame(1, StayVoucher::count());

        $delivery = FeexPayWebhookDelivery::sole();
        $this->assertNotNull($delivery->processed_at);
        $this->assertSame('transaction.successful', $delivery->event);
    }

    public function test_le_mail_de_paiement_propose_la_facture_par_lien_sans_piece_jointe(): void
    {
        $this->sendWebhook($this->payload())->assertOk();

        $sent = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email)
            && str_contains($mail->mailSubject, 'Paiement reçu'));
        $this->assertCount(1, $sent);

        $mail = $sent->first();
        $this->assertSame([], $mail->attachments);
        $this->assertSame('30 000 FCFA', $mail->highlight['value']);
        $this->assertSame('Télécharger ma facture', $mail->actionLabel);

        // Le bouton telecharge le PDF directement, sans connexion.
        $this->get($mail->actionUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_le_mail_de_paiement_propose_d_ajouter_le_sejour_a_l_agenda_google(): void
    {
        $this->sendWebhook($this->payload())->assertOk();

        $mail = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email)
            && str_contains($mail->mailSubject, 'Paiement reçu'))->sole();

        $this->assertSame('Ajouter à mon agenda Google', $mail->secondaryActionLabel);
        $this->assertStringStartsWith('https://calendar.google.com/calendar/render?', $mail->secondaryActionUrl);

        parse_str((string) parse_url($mail->secondaryActionUrl, PHP_URL_QUERY), $query);
        $this->assertSame('TEMPLATE', $query['action']);
        $this->assertSame(
            $this->reservation->check_in->format('Ymd').'T140000/'.$this->reservation->check_out->format('Ymd').'T120000',
            $query['dates']
        );
        $this->reservation->load('room');
        $this->assertSame(
            'Réservation de l\'appartement '.$this->reservation->room->name
                .' du '.$this->reservation->check_in->format('d/m/y').' au '.$this->reservation->check_out->format('d/m/y'),
            $query['details']
        );
    }

    public function test_l_administration_est_prevenue_du_paiement(): void
    {
        config(['mail.admin_notification_address' => 'admin@manoir.test']);

        $this->sendWebhook($this->payload())->assertOk();

        $mail = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test'))->sole();
        $this->assertSame('Séjour payé', $mail->title);
        $this->assertSame('30 000 FCFA', $mail->highlight['value']);
        $this->assertSame('fp-ref-webhook', $mail->details['Référence de paiement']);
    }

    public function test_callback_info_peut_etre_un_objet_json(): void
    {
        $this->sendWebhook($this->payload([
            'callback_info' => ['manoir_payment' => $this->payment->transaction_id],
        ]))->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
    }

    public function test_un_evenement_sandbox_est_ignore_en_live(): void
    {
        config(['feexpay.mode' => 'LIVE']);

        $this->sendWebhook($this->payload(['env' => 'sandbox']))
            ->assertOk()
            ->assertJsonPath('ignored', true);

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_evenement_sandbox_est_traite_en_sandbox(): void
    {
        $this->sendWebhook($this->payload(['env' => 'sandbox']))->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
    }

    public function test_une_signature_invalide_est_refusee(): void
    {
        $this->sendWebhook($this->payload(), ['signature' => 'v1=deadbeef'])
            ->assertStatus(401);

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(0, StayVoucher::count());
        $this->assertSame(0, FeexPayWebhookDelivery::count());
    }

    public function test_un_horodatage_trop_ancien_est_refuse(): void
    {
        $this->sendWebhook($this->payload(), ['timestamp' => time() - 301])
            ->assertStatus(401);

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
    }

    public function test_la_signature_accepte_plusieurs_valeurs_pendant_une_rotation(): void
    {
        $deliveryId = (string) Str::uuid();
        $timestamp = time();
        $rawBody = json_encode($this->payload(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = hash_hmac('sha256', $timestamp.'.'.$deliveryId.'.'.$rawBody, self::SECRET);

        $this->sendWebhook($this->payload(), [
            'delivery_id' => $deliveryId,
            'timestamp' => $timestamp,
            'signature' => 'v1=deadbeef,v1='.$signature,
        ])->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
    }

    public function test_un_meme_delivery_id_n_est_traite_qu_une_fois(): void
    {
        $deliveryId = (string) Str::uuid();

        $this->sendWebhook($this->payload(), ['delivery_id' => $deliveryId])->assertOk();
        $this->sendWebhook($this->payload(), ['delivery_id' => $deliveryId])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertSame(1, StayVoucher::count());
        $this->assertSame(1, FeexPayWebhookDelivery::count());
    }

    public function test_un_envoi_interrompu_est_repris_au_nouvel_essai_de_feexpay(): void
    {
        FeexPayWebhookDelivery::create([
            'delivery_id' => 'envoi-interrompu',
            'reference' => 'fp-ref-webhook',
            'status' => 'SUCCESSFUL',
            'received_at' => now()->subMinutes(2),
        ]);

        $this->sendWebhook($this->payload(), ['delivery_id' => 'envoi-interrompu'])
            ->assertOk()
            ->assertJsonPath('payment_id', $this->payment->id);

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
        $this->assertNotNull(FeexPayWebhookDelivery::sole()->processed_at);
    }

    public function test_un_succes_annonce_apres_un_echec_confirme_le_sejour(): void
    {
        $this->sendWebhook($this->payload(['status' => 'TIMEOUT']))->assertOk();
        $this->assertSame(Payment::STATUS_FAILED, $this->payment->fresh()->status);

        $this->sendWebhook($this->payload())->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame(1, StayVoucher::count());
    }

    public function test_le_second_essai_reussi_du_client_confirme_le_sejour(): void
    {
        $this->payment->forceFill(['provider_reference' => 'fp-premier-essai'])->save();

        $this->sendWebhook($this->payload())->assertOk();

        $payment = $this->payment->fresh();
        $this->assertSame(Payment::STATUS_SUCCESS, $payment->status);
        $this->assertSame('fp-ref-webhook', $payment->provider_reference);
    }

    public function test_un_second_essai_refuse_ne_remplace_pas_la_transaction_suivie(): void
    {
        $this->payment->forceFill(['provider_reference' => 'fp-premier-essai'])->save();

        $this->sendWebhook($this->payload(['status' => 'FAILED']))->assertOk();

        $payment = $this->payment->fresh();
        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertSame('fp-premier-essai', $payment->provider_reference);
    }

    public function test_un_client_qui_paie_deux_fois_est_signale_a_l_administration(): void
    {
        config(['mail.admin_notification_address' => 'equipe@example.com']);
        $this->sendWebhook($this->payload())->assertOk();

        $this->sendWebhook($this->payload(['reference' => 'fp-second-paiement']))->assertOk();
        $this->sendWebhook($this->payload(['reference' => 'fp-second-paiement']))->assertOk();

        $this->assertSame('fp-ref-webhook', $this->payment->fresh()->provider_reference);
        $this->assertSame(1, StayVoucher::count());
        $this->assertCount(1, $this->alertesPourLaTransaction('fp-second-paiement'));
    }

    public function test_un_succes_sans_notre_reference_ne_confirme_rien_et_previent_l_administration(): void
    {
        config(['mail.admin_notification_address' => 'equipe@example.com']);
        // Reference annoncee par un navigateur : elle ne prouve pas que ce paiement est le sien.
        $this->payment->forceFill(['provider_reference' => 'fp-ref-webhook'])->save();

        $this->sendWebhook($this->payload(['callback_info' => '']))->assertOk();

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(0, StayVoucher::count());
        $this->assertCount(1, $this->alertesPourLaTransaction('fp-ref-webhook'));
    }

    public function test_un_rappel_sans_reference_d_un_paiement_deja_confirme_ne_previent_personne(): void
    {
        config(['mail.admin_notification_address' => 'equipe@example.com']);
        $this->sendWebhook($this->payload())->assertOk();

        $this->sendWebhook($this->payload(['callback_info' => '']))->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
        $this->assertCount(0, $this->alertesPourLaTransaction('fp-ref-webhook'));
    }

    /** @return Collection<int, ManoirNotificationMail> */
    private function alertesPourLaTransaction(string $reference): Collection
    {
        return Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('equipe@example.com')
            && ($mail->details['Transaction à vérifier'] ?? null) === $reference);
    }

    public function test_un_evenement_duplique_avec_un_nouveau_delivery_id_ne_cree_pas_de_second_bon(): void
    {
        $this->sendWebhook($this->payload())->assertOk();
        $this->sendWebhook($this->payload())->assertOk();

        $this->assertSame(1, StayVoucher::count());
        $this->assertSame(2, FeexPayWebhookDelivery::count());
    }

    public function test_un_echec_marque_le_paiement_failed(): void
    {
        $this->sendWebhook($this->payload([
            'status' => 'FAILED',
            'reason' => 'LOW_BALANCE_OR_PAYEE_LIMIT_REACHED_OR_NOT_ALLOWED',
        ]))->assertOk();

        $payment = $this->payment->fresh();

        $this->assertSame(Payment::STATUS_FAILED, $payment->status);
        $this->assertSame('FAILED', $payment->provider_status);
        $this->assertSame('fp-ref-webhook', $payment->provider_reference);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_statut_inconnu_laisse_le_paiement_en_attente_puis_le_succes_est_retenu(): void
    {
        $this->sendWebhook($this->payload(['status' => 'PROCESSING']))->assertOk();

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame('VALIDEE_PAIEMENT_REQUIS', $this->reservation->fresh()->status);

        $this->sendWebhook($this->payload())->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
    }

    public function test_un_montant_inferieur_ne_valide_pas_le_paiement(): void
    {
        $this->sendWebhook($this->payload(['amount' => 10]))->assertOk();

        $payment = $this->payment->fresh();

        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertSame('AMOUNT_MISMATCH', $payment->provider_status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_succes_sans_montant_n_est_pas_valide(): void
    {
        $payload = $this->payload();
        unset($payload['amount']);

        $this->sendWebhook($payload)->assertOk();

        $payment = $this->payment->fresh();

        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_une_transaction_inconnue_est_ignoree_sans_erreur(): void
    {
        $this->sendWebhook($this->payload([
            'reference' => 'fp-inconnue',
            'callback_info' => json_encode(['manoir_payment' => 'MANOIRINCONNU']),
        ]))->assertOk()->assertJsonPath('received', true);

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(1, FeexPayWebhookDelivery::count());
    }

    public function test_les_evenements_de_payout_sont_ignores(): void
    {
        $this->sendWebhook($this->payload(), ['event' => 'payout.successful'])
            ->assertOk()
            ->assertJsonPath('ignored', true);

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(0, FeexPayWebhookDelivery::count());
    }

    public function test_un_webhook_sans_secret_configure_est_refuse(): void
    {
        config(['feexpay.webhook_secret' => '']);

        $this->sendWebhook($this->payload(), ['secret' => ''])
            ->assertStatus(503);

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
    }
}
