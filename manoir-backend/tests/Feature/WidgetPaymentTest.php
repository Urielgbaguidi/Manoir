<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\Payment;
use App\Models\StayVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Fixtures\FakePaymentProvider;
use Tests\Fixtures\FakeTransaction;
use Tests\Fixtures\PaysAStay;
use Tests\TestCase;

/**
 * Prestataires dont la fenetre cree la transaction dans le navigateur (KkiaPay,
 * FeexPay) : elle n'annonce qu'une reference, relue par le serveur.
 */
class WidgetPaymentTest extends TestCase
{
    use PaysAStay;
    use RefreshDatabase;

    private FakePaymentProvider $prestataire;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->creerSejourAPayer();
        $this->prestataire = $this->utiliser(new FakePaymentProvider('kkiapay'));
    }

    /** FeexPay renvoie toujours notre reference ; son sandbox simule le Mobile Money. */
    private function avecFeexPay(bool $sandbox = false): void
    {
        $this->prestataire = $this->utiliser(new FakePaymentProvider('feexpay', trustsWidget: $sandbox, alwaysReturnsReference: true));
    }

    /** Le client a lance une transaction dans la fenetre. */
    private function transaction(string $id, string $statut, int $montant = 30000, ?string $canal = null): void
    {
        $this->prestataire->answers($id, new FakeTransaction($statut, $montant, $this->notreReference(), $canal, 'LOW_BALANCE'));
    }

    public function test_la_fenetre_est_preparee_une_seule_fois(): void
    {
        $response = $this->preparer()
            ->assertCreated()
            ->assertJsonPath('kkiapay', ['transaction' => null, 'amount' => 30000])
            ->assertJsonPath('feexpay', null);

        $this->actingAsJwt($this->client)
            ->getJson('/api/payments/'.$response->json('payment.id').'/status')
            ->assertOk()
            ->assertJsonPath('kkiapay', null);
    }

    public function test_un_paiement_confirme_par_le_prestataire_valide_le_sejour(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('abc123', 'SUCCESSFUL', canal: 'mtn');

        $this->verifier($paymentId, ['transaction_id' => 'abc123'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('payment.channel', 'mtn')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame('abc123', StayVoucher::sole()->transaction_reference);
    }

    public function test_un_succes_annonce_mais_refuse_par_le_prestataire_n_est_pas_valide(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('abc123', 'FAILED');

        $response = $this->verifier($paymentId, ['transaction_id' => 'abc123', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'failed');

        // Le motif technique reste interne.
        $this->assertStringNotContainsString('LOW_BALANCE', $response->getContent());
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_en_production_une_transaction_de_test_ne_valide_aucun_sejour(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('abc123', 'SUCCESSFUL');
        $this->prestataire->testMoney = true;
        $this->app['env'] = 'production';

        $this->verifier($paymentId, ['transaction_id' => 'abc123'])->assertStatus(503);
        $this->webhook('kkiapay', 'abc123', ['payment_references' => [$this->notreReference()]])->assertStatus(503);
        $this->preparer()->assertStatus(503);

        $this->assertSame('pending', Payment::sole()->status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_une_transaction_inventee_trop_faible_ou_d_un_autre_paiement_ne_valide_rien(): void
    {
        $paymentId = $this->preparer()->json('payment.id');

        $this->verifier($paymentId, ['transaction_id' => 'inventee'])->assertJsonPath('payment.status', 'pending');

        $this->prestataire->answers('autre', new FakeTransaction(paymentReference: 'MANOIR999AUTRE'));
        $this->verifier($paymentId, ['transaction_id' => 'autre'])->assertStatus(422);

        $this->transaction('faible', 'SUCCESSFUL', 100);
        $this->verifier($paymentId, ['transaction_id' => 'faible'])->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_une_transaction_ne_peut_pas_regler_deux_paiements(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        // KkiaPay ne renvoie pas toujours la reference : l'unicite protege seule.
        $this->prestataire->answers('abc123', new FakeTransaction);
        $this->verifier($paymentId, ['transaction_id' => 'abc123'])->assertJsonPath('payment.status', 'success');

        $autre = $this->reservation->replicate()->fill([
            'check_in' => now()->addDays(30)->toDateString(),
            'check_out' => now()->addDays(32)->toDateString(),
            'status' => 'VALIDEE_PAIEMENT_REQUIS',
            'payment_deadline' => now()->addHours(12),
        ]);
        $autre->save();
        $this->reservation = $autre;

        $this->verifier($this->preparer()->json('payment.id'), ['transaction_id' => 'abc123'])->assertStatus(409);
        $this->assertSame(1, StayVoucher::count());
    }

    public function test_un_echec_puis_un_succes_dans_la_meme_fenetre_valide_le_paiement(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('essai1', 'DECLINED');
        $this->verifier($paymentId, ['transaction_id' => 'essai1'])
            ->assertJsonPath('payment.status', 'failed')
            ->assertJsonPath('payment.provider_status', 'DECLINED');

        // Le meme paiement est repropose.
        $this->preparer()->assertCreated()->assertJsonPath('payment.id', $paymentId);

        $this->transaction('essai2', 'SUCCESSFUL');
        $this->verifier($paymentId, ['transaction_id' => 'essai2'])->assertJsonPath('payment.status', 'success');
        $this->assertSame('essai2', Payment::sole()->provider_reference);
    }

    public function test_un_paiement_en_attente_est_retrouve_au_rechargement(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('abc123', 'PENDING');
        $this->verifier($paymentId, ['transaction_id' => 'abc123'])->assertOk()->assertJsonPath('payment.status', 'pending');

        // Le client valide sur son telephone puis recharge la page.
        $this->transaction('abc123', 'SUCCESSFUL');
        $this->preparer()
            ->assertCreated()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'success');
    }

    public function test_le_webhook_confirme_meme_si_le_client_n_est_jamais_revenu(): void
    {
        $this->preparer();
        $annonce = ['payment_references' => [$this->notreReference()]];
        $this->transaction('essai1', 'DECLINED');
        $this->webhook('kkiapay', 'essai1', $annonce)->assertOk();
        $this->assertSame(Payment::STATUS_FAILED, Payment::sole()->status);

        $this->transaction('essai2', 'SUCCESSFUL');
        $this->webhook('kkiapay', 'essai2', $annonce)->assertOk()->assertJsonPath('ignored', false);
        $this->webhook('kkiapay', 'essai2', $annonce)->assertOk();

        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame(1, StayVoucher::count());
    }

    public function test_le_webhook_ne_croit_que_le_prestataire(): void
    {
        $this->preparer();
        $annonce = ['payment_references' => [$this->notreReference()], 'status' => 'SUCCESSFUL', 'amount' => 30000];

        $this->webhook('kkiapay', 'inventee', $annonce)->assertOk();
        $this->transaction('abc123', 'PENDING');
        $this->webhook('kkiapay', 'abc123', $annonce)->assertOk();

        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_succes_sans_notre_reference_est_a_verifier_par_l_administration(): void
    {
        config(['mail.admin_notification_address' => 'equipe@example.com']);
        $this->avecFeexPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->prestataire->answers('fp-ref-1', new FakeTransaction);

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1'])->assertOk()->assertJsonPath('payment.status', 'pending');
        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1'])->assertOk();

        $this->assertSame(0, StayVoucher::count());
        $this->assertSame('REFERENCE_MISSING', Payment::sole()->provider_status);
        $this->assertNotSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        // Une seule alerte, meme si le client recharge la page.
        $this->assertCount(1, Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('equipe@example.com')
            && str_contains($mail->mailSubject, 'Paiement à vérifier')
            && $mail->details['Transaction à vérifier'] === 'fp-ref-1'));
    }

    public function test_le_moyen_de_paiement_vient_du_reseau_renvoye_par_la_fenetre(): void
    {
        $this->avecFeexPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('fp-ref-1', 'SUCCESSFUL');

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'outcome' => 'success', 'network' => 'MTN'])
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('payment.channel', 'mtn')
            ->assertJsonPath('payment.method', 'MOBILE');
    }

    public function test_le_prestataire_l_emporte_sur_le_reseau_annonce(): void
    {
        $this->avecFeexPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('fp-ref-1', 'SUCCESSFUL', canal: 'card');

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'outcome' => 'success', 'network' => 'MTN'])
            ->assertJsonPath('payment.method', 'CARD');
    }

    public function test_un_paiement_deja_confirme_recoit_seulement_le_moyen_manquant(): void
    {
        $this->avecFeexPay();
        $paymentId = $this->preparer()->json('payment.id');
        Payment::findOrFail($paymentId)->forceFill(['status' => Payment::STATUS_SUCCESS, 'paid_at' => now()])->save();

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'network' => 'BMO'])->assertJsonPath('payment.method', 'WALLET');
        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'network' => 'MTN'])->assertJsonPath('payment.method', 'WALLET');
    }

    public function test_un_reseau_inconnu_n_est_pas_enregistre(): void
    {
        $this->avecFeexPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('fp-ref-1', 'SUCCESSFUL');

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'outcome' => 'success', 'network' => '<b>test</b>'])
            ->assertOk()
            ->assertJsonPath('payment.channel', null)
            ->assertJsonPath('payment.method', null);
    }

    public function test_en_sandbox_le_resultat_simule_par_la_fenetre_est_retenu(): void
    {
        $this->avecFeexPay(sandbox: true);
        $paymentId = $this->preparer()->json('payment.id');

        $this->verifier($paymentId, ['transaction_id' => 'ref_factice', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            // Seul le Mobile Money est simule par le SDK.
            ->assertJsonPath('payment.method', 'MOBILE');

        $this->assertSame('SANDBOX', Payment::findOrFail($paymentId)->metadata['unverified_widget_result']);
    }

    public function test_en_sandbox_un_echec_annonce_par_la_fenetre_est_enregistre(): void
    {
        $this->avecFeexPay(sandbox: true);
        $paymentId = $this->preparer()->json('payment.id');

        $this->verifier($paymentId, ['transaction_id' => 'ref-echec', 'outcome' => 'failed'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'failed');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_en_sandbox_une_carte_est_suivie_jusqu_a_sa_validation(): void
    {
        $this->avecFeexPay(sandbox: true);
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('carte-1', 'PENDING');

        // Page de carte ouverte : meme un succes annonce ne suffit pas.
        $this->verifier($paymentId, ['transaction_id' => 'carte-1'])->assertJsonPath('payment.status', 'pending');
        $this->verifier($paymentId, ['transaction_id' => 'carte-1', 'outcome' => 'success'])->assertJsonPath('payment.status', 'pending');

        $this->transaction('carte-1', 'SUCCESSFUL');
        $this->verifier($paymentId, ['transaction_id' => 'carte-1'])
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame('carte-1', StayVoucher::sole()->transaction_reference);
        $this->assertArrayNotHasKey('unverified_widget_result', (array) Payment::sole()->metadata);
    }

    public function test_en_sandbox_la_reference_factice_peut_servir_a_plusieurs_paiements(): void
    {
        $this->avecFeexPay(sandbox: true);
        $premier = $this->preparer()->json('payment.id');
        $this->verifier($premier, ['transaction_id' => 'ref_factice', 'outcome' => 'success'])->assertOk();

        $autreReservation = $this->reservation->replicate()->fill([
            'check_in' => now()->addDays(20)->toDateString(),
            'check_out' => now()->addDays(22)->toDateString(),
        ]);
        $autreReservation->save();
        $autre = Payment::create([
            'reservation_id' => $autreReservation->id,
            'payment_method' => 'widget',
            'provider' => 'feexpay',
            'transaction_id' => 'MANOIRAUTRE',
            'idempotency_key' => (string) Str::uuid(),
            'payment_type' => Payment::TYPE_STAY,
            'status' => Payment::STATUS_PENDING,
            'amount' => 30000,
        ]);

        $this->verifier($autre->id, ['transaction_id' => 'ref_factice', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'success');
    }
}
