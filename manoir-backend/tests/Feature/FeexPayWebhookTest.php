<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\FeexPayWebhookDelivery;
use App\Models\Payment;
use App\Models\StayVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\FakePaymentProvider;
use Tests\Fixtures\PaysAStay;
use Tests\TestCase;

/**
 * Webhook FeexPay : deduplication et application du statut.
 *
 * Le webhook peut arriver avant le retour du navigateur (carte notamment) :
 * le paiement est alors retrouve par notre `transaction_id`.
 */
class FeexPayWebhookTest extends TestCase
{
    use PaysAStay;
    use RefreshDatabase;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->creerSejourAPayer();
        $this->utiliser(new FakePaymentProvider('feexpay', alwaysReturnsReference: true));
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
     */
    private function envoyer(array $overrides = [], ?string $deliveryId = null, string $signature = 'valide'): TestResponse
    {
        return $this->postJson('/api/webhooks/feexpay', FakePaymentProvider::notification('fp-ref-webhook', [
            'payment_references' => [$this->payment->transaction_id],
            'status' => 'SUCCESSFUL',
            'amount' => 30000,
            'channel' => 'card',
            'delivery_id' => $deliveryId ?? (string) Str::uuid(),
            ...$overrides,
        ]), ['x-signature' => $signature, 'x-feexpay-event' => 'transaction.successful']);
    }

    public function test_un_webhook_signe_confirme_le_paiement_et_rattache_la_reference(): void
    {
        $this->assertNull($this->payment->provider_reference);

        $this->envoyer()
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
        $this->envoyer()->assertOk();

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
        $this->envoyer()->assertOk();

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

        $this->envoyer()->assertOk();

        $mail = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test'))->sole();
        $this->assertSame('Séjour payé', $mail->title);
        $this->assertSame('30 000 FCFA', $mail->highlight['value']);
        $this->assertSame('fp-ref-webhook', $mail->details['Référence de paiement']);
    }

    public function test_une_signature_invalide_est_refusee(): void
    {
        $this->envoyer(signature: 'mauvaise')
            ->assertStatus(401);

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(0, StayVoucher::count());
        $this->assertSame(0, FeexPayWebhookDelivery::count());
    }

    public function test_un_meme_delivery_id_n_est_traite_qu_une_fois(): void
    {
        $deliveryId = (string) Str::uuid();

        $this->envoyer(deliveryId: $deliveryId)->assertOk();
        $this->envoyer(deliveryId: $deliveryId)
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

        $this->envoyer(deliveryId: 'envoi-interrompu')
            ->assertOk()
            ->assertJsonPath('payment_id', $this->payment->id);

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
        $this->assertNotNull(FeexPayWebhookDelivery::sole()->processed_at);
    }

    public function test_un_succes_annonce_apres_un_echec_confirme_le_sejour(): void
    {
        $this->envoyer(['status' => 'FAILED'])->assertOk();
        $this->assertSame(Payment::STATUS_FAILED, $this->payment->fresh()->status);

        $this->envoyer()->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame(1, StayVoucher::count());
    }

    public function test_le_second_essai_reussi_du_client_confirme_le_sejour(): void
    {
        $this->payment->forceFill(['provider_reference' => 'fp-premier-essai'])->save();

        $this->envoyer()->assertOk();

        $payment = $this->payment->fresh();
        $this->assertSame(Payment::STATUS_SUCCESS, $payment->status);
        $this->assertSame('fp-ref-webhook', $payment->provider_reference);
    }

    public function test_un_second_essai_refuse_ne_remplace_pas_la_transaction_suivie(): void
    {
        $this->payment->forceFill(['provider_reference' => 'fp-premier-essai'])->save();

        $this->envoyer(['status' => 'FAILED'])->assertOk();

        $payment = $this->payment->fresh();
        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertSame('fp-premier-essai', $payment->provider_reference);
    }

    public function test_un_client_qui_paie_deux_fois_est_signale_a_l_administration(): void
    {
        config(['mail.admin_notification_address' => 'equipe@example.com']);
        $this->envoyer()->assertOk();

        $this->envoyer(['transaction' => 'fp-second-paiement'])->assertOk();
        $this->envoyer(['transaction' => 'fp-second-paiement'])->assertOk();

        $this->assertSame('fp-ref-webhook', $this->payment->fresh()->provider_reference);
        $this->assertSame(1, StayVoucher::count());
        $this->assertCount(1, $this->alertesPourLaTransaction('fp-second-paiement'));
    }

    public function test_un_succes_sans_notre_reference_ne_confirme_rien_et_previent_l_administration(): void
    {
        config(['mail.admin_notification_address' => 'equipe@example.com']);
        // Reference annoncee par un navigateur : elle ne prouve pas que ce paiement est le sien.
        $this->payment->forceFill(['provider_reference' => 'fp-ref-webhook'])->save();

        $this->envoyer(['payment_references' => []])->assertOk();

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(0, StayVoucher::count());
        $this->assertCount(1, $this->alertesPourLaTransaction('fp-ref-webhook'));
    }

    public function test_un_rappel_sans_reference_d_un_paiement_deja_confirme_ne_previent_personne(): void
    {
        config(['mail.admin_notification_address' => 'equipe@example.com']);
        $this->envoyer()->assertOk();

        $this->envoyer(['payment_references' => []])->assertOk();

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
        $this->envoyer()->assertOk();
        $this->envoyer()->assertOk();

        $this->assertSame(1, StayVoucher::count());
        $this->assertSame(2, FeexPayWebhookDelivery::count());
    }

    public function test_un_echec_marque_le_paiement_failed(): void
    {
        $this->envoyer([
            'status' => 'FAILED',
            'failure_message' => 'LOW_BALANCE_OR_PAYEE_LIMIT_REACHED_OR_NOT_ALLOWED',
        ])->assertOk();

        $payment = $this->payment->fresh();

        $this->assertSame(Payment::STATUS_FAILED, $payment->status);
        $this->assertSame('FAILED', $payment->provider_status);
        $this->assertSame('fp-ref-webhook', $payment->provider_reference);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_statut_inconnu_laisse_le_paiement_en_attente_puis_le_succes_est_retenu(): void
    {
        $this->envoyer(['status' => 'PENDING'])->assertOk();

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame('VALIDEE_PAIEMENT_REQUIS', $this->reservation->fresh()->status);

        $this->envoyer()->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, $this->payment->fresh()->status);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
    }

    public function test_un_montant_inferieur_ne_valide_pas_le_paiement(): void
    {
        $this->envoyer(['amount' => 10])->assertOk();

        $payment = $this->payment->fresh();

        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertSame('AMOUNT_MISMATCH', $payment->provider_status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_succes_sans_montant_n_est_pas_valide(): void
    {
        $this->envoyer(['amount' => null])->assertOk();

        $payment = $this->payment->fresh();

        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_une_transaction_inconnue_est_ignoree_sans_erreur(): void
    {
        $this->envoyer([
            'transaction' => 'fp-inconnue',
            'payment_references' => ['MANOIRINCONNU'],
        ])->assertOk()->assertJsonPath('received', true);

        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(1, FeexPayWebhookDelivery::count());
    }
}
