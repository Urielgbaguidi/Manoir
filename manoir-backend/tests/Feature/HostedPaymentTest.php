<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\Payment;
use App\Models\StayVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\FakePaymentProvider;
use Tests\Fixtures\FakeTransaction;
use Tests\Fixtures\PaysAStay;
use Tests\TestCase;

/**
 * Prestataires dont le serveur ouvre la transaction (Moneroo, FedaPay) : le
 * statut est toujours relu chez eux, le navigateur et le webhook ne font que
 * signaler.
 */
class HostedPaymentTest extends TestCase
{
    use PaysAStay;
    use RefreshDatabase;

    private FakePaymentProvider $prestataire;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->creerSejourAPayer();
        $this->prestataire = $this->utiliser(new FakePaymentProvider('moneroo', serverSide: true));
    }

    private function repondre(string $statut, ?int $montant = 30000, ?string $reference = null, string $transaction = 'tx-1'): void
    {
        $this->prestataire->answers($transaction, new FakeTransaction($statut, $montant, $reference ?? $this->notreReference(), 'mtn', 'Refus'));
    }

    public function test_le_serveur_ouvre_la_transaction_et_renvoie_de_quoi_payer(): void
    {
        $this->preparer()
            ->assertCreated()
            ->assertJsonPath('moneroo', ['transaction' => 'tx-1', 'amount' => 30000])
            ->assertJsonPath('fedapay', null)
            ->assertJsonPath('payment.provider', 'moneroo');

        $this->assertSame('tx-1', Payment::sole()->provider_reference);
    }

    public function test_un_paiement_reussi_chez_le_prestataire_confirme_le_sejour(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('SUCCESSFUL');

        $this->verifier($paymentId)
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('payment.channel', 'mtn')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame('tx-1', StayVoucher::sole()->transaction_reference);
    }

    public function test_un_succes_annonce_par_le_navigateur_ne_suffit_jamais(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('PENDING');

        // Autre transaction et faux resultat envoyes par le client : ignores.
        $this->verifier($paymentId, ['transaction_id' => 'autre', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
        $this->assertSame(['tx-1'], $this->prestataire->verified);
    }

    public function test_un_refus_non_definitif_est_retente_sur_la_meme_transaction(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('DECLINED');

        $this->verifier($paymentId)
            ->assertJsonPath('payment.status', 'failed')
            ->assertJsonPath('payment.provider_status', 'DECLINED')
            ->assertJsonPath('reservation_status', 'VALIDEE_PAIEMENT_REQUIS');

        // Meme paiement, meme transaction, donc pas de double debit.
        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('moneroo.transaction', 'tx-1');
        $this->assertSame(1, $this->prestataire->opened);

        $this->repondre('SUCCESSFUL');
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'success');
        $this->assertNull(Payment::sole()->failure_reason);
    }

    public function test_un_nouvel_essai_en_cours_remet_le_paiement_en_attente(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('DECLINED');
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'failed');

        $this->repondre('PENDING');

        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');
    }

    public function test_apres_un_refus_definitif_un_nouveau_paiement_est_ouvert(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('FAILED');

        $this->verifier($paymentId)
            ->assertJsonPath('payment.status', 'failed')
            ->assertJsonPath('reservation_status', 'VALIDEE_PAIEMENT_REQUIS');
        $this->assertSame(0, StayVoucher::count());

        $nouveau = $this->preparer()->assertCreated()->assertJsonPath('moneroo.transaction', 'tx-2')->json('payment.id');
        $this->assertNotSame($paymentId, $nouveau);

        $this->repondre('SUCCESSFUL', transaction: 'tx-2');
        $this->verifier($nouveau)->assertJsonPath('payment.status', 'success');
    }

    public function test_annuler_chez_le_prestataire_laisse_le_paiement_en_attente(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre(Payment::PROVIDER_ABANDONED);

        // Rien n'a ete soumis a l'operateur : ce n'est pas un echec.
        $this->verifier($paymentId, ['outcome' => 'failed'])
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('reservation_status', 'VALIDEE_PAIEMENT_REQUIS');

        // Reprise : meme paiement, nouvelle transaction (l'ancienne est close).
        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('moneroo.transaction', 'tx-2');

        $this->repondre('SUCCESSFUL', transaction: 'tx-2');
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'success');
        $this->assertSame(1, Payment::count());
    }

    public function test_un_paiement_quitte_est_repris_puis_confirme_une_seule_fois_par_le_webhook(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('PENDING');

        // Le client revient sans avoir paye : toujours en attente, et payable.
        $this->verifier($paymentId, ['outcome' => 'failed'])->assertJsonPath('payment.status', 'pending');

        $this->travel(5)->hours();
        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('moneroo.transaction', 'tx-1');
        $this->assertSame(1, $this->prestataire->opened);

        // Connexion perdue pendant le paiement : seul le webhook l'annonce.
        $this->repondre('SUCCESSFUL');
        $this->webhook('moneroo', 'tx-1')->assertOk()->assertJsonPath('ignored', false);
        $this->webhook('moneroo', 'tx-1')->assertOk();

        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);

        // Ce que la page du client lit en arriere-plan.
        $this->actingAsJwt($this->client)->getJson("/api/payments/{$paymentId}/status")
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('voucher.id', StayVoucher::sole()->id);
    }

    public function test_une_annulation_annoncee_n_efface_pas_un_paiement_accepte(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('SUCCESSFUL');

        $this->verifier($paymentId, ['outcome' => 'failed'])->assertJsonPath('payment.status', 'success');
        $this->verifier($paymentId, ['outcome' => 'failed'])->assertJsonPath('payment.status', 'success');
    }

    public function test_le_webhook_enregistre_le_refus_puis_le_paiement_accepte(): void
    {
        $this->preparer();

        $this->repondre('DECLINED');
        $this->webhook('moneroo', 'tx-1')->assertOk();
        $this->assertSame(Payment::STATUS_FAILED, Payment::sole()->status);

        $this->repondre('SUCCESSFUL');
        $this->webhook('moneroo', 'tx-1')->assertOk();
        $this->assertSame(Payment::STATUS_SUCCESS, Payment::sole()->status);
    }

    public function test_un_paiement_deja_accepte_n_est_pas_repropose(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('SUCCESSFUL');

        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('moneroo', null);
    }

    /**
     * @return array<string, array{int|null, string|null}>
     */
    public static function preuvesInsuffisantes(): array
    {
        return [
            'montant inferieur' => [100, null],
            'montant inconnu ou autre devise' => [null, null],
            'autre reference' => [30000, 'MANOIR999AUTRE'],
        ];
    }

    #[DataProvider('preuvesInsuffisantes')]
    public function test_un_succes_qui_ne_prouve_pas_ce_paiement_ne_valide_rien(?int $montant, ?string $reference): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('SUCCESSFUL', $montant, $reference);

        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_le_lien_de_facture_du_mail_ne_reprend_pas_l_adresse_du_webhook(): void
    {
        $this->preparer();
        $this->repondre('SUCCESSFUL');

        $this->webhook('moneroo', 'tx-1', hote: 'exemple.ngrok-free.dev')->assertOk();

        Mail::assertSent(ManoirNotificationMail::class, function (ManoirNotificationMail $mail): bool {
            if ($mail->actionLabel !== 'Télécharger ma facture') {
                return false;
            }
            $this->assertStringStartsWith(config('app.url').'/', $mail->actionUrl);
            $this->get($mail->actionUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');

            return true;
        });
    }

    public function test_le_webhook_ne_croit_pas_son_contenu_mais_le_prestataire(): void
    {
        $this->preparer();
        $this->repondre('PENDING');

        $this->webhook('moneroo', 'tx-1', ['status' => 'SUCCESSFUL', 'amount' => 30000])->assertOk();

        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);
    }

    public function test_un_webhook_mal_signe_est_refuse(): void
    {
        $this->preparer();
        $this->repondre('SUCCESSFUL');

        $this->webhook('moneroo', 'tx-1', signature: 'mauvaise')->assertUnauthorized();

        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);
    }

    public function test_le_webhook_demande_un_nouvel_envoi_si_le_statut_est_illisible(): void
    {
        $this->preparer();
        $this->prestataire->answers('tx-1', FakeTransaction::unreachable());

        $this->webhook('moneroo', 'tx-1')->assertStatus(503);
    }

    public function test_le_webhook_ignore_ce_qui_ne_concerne_pas_le_site(): void
    {
        $this->webhook('moneroo', 'inconnue')->assertOk()->assertJsonPath('ignored', true);
        // Evenement sans rapport avec un paiement.
        $this->call('POST', '/api/webhooks/moneroo', server: ['HTTP_X_SIGNATURE' => 'valide', 'HTTP_ACCEPT' => 'application/json'], content: 'null')
            ->assertOk()
            ->assertJsonPath('ignored', true);
        // Prestataire connu de la route, mais absent de cet environnement.
        $this->webhook('fedapay', 'tx-1')->assertNotFound();

        $this->assertSame([], $this->prestataire->verified);
    }

    public function test_un_prestataire_injoignable_n_ouvre_rien(): void
    {
        $this->prestataire->refusesToOpen = true;

        $this->preparer()->assertStatus(502)->assertJsonMissingPath('moneroo');

        $this->assertNull(Payment::sole()->provider_reference);
    }

    public function test_un_paiement_en_cours_reste_suivi_apres_le_changement_de_prestataire(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->repondre('SUCCESSFUL');

        $this->utiliser(new FakePaymentProvider('fedapay', serverSide: true), $this->prestataire);

        $this->verifier($paymentId)->assertOk()->assertJsonPath('payment.status', 'success');
    }
}
