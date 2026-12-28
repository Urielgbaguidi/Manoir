<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayExtension;
use App\Models\StayVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View as ViewContract;
use Tests\TestCase;

/**
 * Prolongation : regles verifiees cote serveur, validation admin, puis
 * paiement.
 */
class StayExtensionTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private User $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::preventStrayRequests();
        $this->room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create();
        $this->admin = User::factory()->admin()->create(['email' => 'admin@manoir.test']);
    }

    private function sejour(string $status = 'SEJOUR_PAYE', int $arriveeIlYA = 2, int $departDans = 2): Reservation
    {
        return Reservation::create([
            'user_id' => $this->client->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => now()->subDays($arriveeIlYA)->toDateString(),
            'check_out' => now()->addDays($departDans)->toDateString(),
            'guests' => 1,
            'total_price' => 120000,
            'stay_amount' => 120000,
            'deposit_amount' => 0,
            'status' => $status,
        ]);
    }

    private function demander(Reservation $reservation, int $nuits = 2): TestResponse
    {
        return $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$reservation->id}/extensions", [
                'new_check_out' => $reservation->check_out->copy()->addDays($nuits)->toDateString(),
            ]);
    }

    public function test_un_client_en_sejour_depuis_au_moins_un_jour_peut_demander_une_prolongation(): void
    {
        $reservation = $this->sejour();

        $this->demander($reservation)
            ->assertCreated()
            ->assertJsonPath('extension.status', StayExtension::STATUS_PENDING)
            ->assertJsonPath('extension.nights', 2);

        $extension = StayExtension::sole();
        $this->assertSame(2 * (int) $this->room->base_price, $extension->amount);
        // Rien ne change avant validation et paiement.
        $this->assertTrue($reservation->fresh()->check_out->isSameDay($reservation->check_out));
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && $mail->details['Type de demande'] === 'Prolongation de séjour');
    }

    public function test_un_sejour_non_paye_ne_peut_pas_etre_prolonge(): void
    {
        $this->demander($this->sejour('VALIDEE_PAIEMENT_REQUIS'))->assertStatus(422);
        $this->demander($this->sejour('EN_ATTENTE'))->assertStatus(422);

        $this->assertSame(0, StayExtension::count());
    }

    public function test_il_faut_au_moins_une_journee_passee_dans_l_appartement(): void
    {
        $this->demander($this->sejour(arriveeIlYA: 0))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Une prolongation n\'est possible qu\'après au moins une journée passée dans l\'appartement.');
    }

    public function test_un_sejour_termine_ne_peut_plus_etre_prolonge(): void
    {
        $this->demander($this->sejour(arriveeIlYA: 5, departDans: -1))->assertStatus(422);
    }

    public function test_la_nouvelle_date_doit_suivre_le_depart_actuel(): void
    {
        $reservation = $this->sejour();

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$reservation->id}/extensions", ['new_check_out' => $reservation->check_out->toDateString()])
            ->assertStatus(422);
    }

    public function test_une_seule_demande_en_cours_a_la_fois(): void
    {
        $reservation = $this->sejour();

        $this->demander($reservation)->assertCreated();
        $this->demander($reservation, 3)->assertStatus(422);

        $this->assertSame(1, StayExtension::count());
    }

    public function test_les_nuits_deja_prises_ne_peuvent_pas_etre_demandees(): void
    {
        $reservation = $this->sejour();
        Reservation::create([
            'user_id' => User::factory()->create()->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => $reservation->check_out->toDateString(),
            'check_out' => $reservation->check_out->copy()->addDays(3)->toDateString(),
            'guests' => 1, 'total_price' => 1, 'stay_amount' => 1, 'status' => 'SEJOUR_PAYE',
        ]);

        $this->demander($reservation)->assertStatus(422);
    }

    public function test_le_paiement_est_impossible_avant_la_validation_admin(): void
    {
        $reservation = $this->sejour();
        $this->demander($reservation)->assertCreated();
        $extension = StayExtension::sole();

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/extensions/{$extension->id}/payments")
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    /** Paiement du sejour et sa facture, comme apres un paiement confirme. */
    private function factureDuSejour(Reservation $reservation): StayVoucher
    {
        $paiement = Payment::create([
            'reservation_id' => $reservation->id,
            'payment_method' => 'widget',
            'provider' => 'feexpay',
            'transaction_id' => 'MANOIRRECU',
            'payment_type' => Payment::TYPE_STAY,
            'status' => Payment::STATUS_SUCCESS,
            'amount' => 120000,
            'paid_at' => now(),
        ]);

        return StayVoucher::create([
            'payment_id' => $paiement->id,
            'reservation_id' => $reservation->id,
            'number' => 'BS-2026-000001',
            'transaction_reference' => 'recu-1',
            'amount' => 120000,
            'issued_at' => now(),
        ]);
    }

    public function test_validation_puis_paiement_prolonge_le_sejour_et_met_a_jour_la_facture(): void
    {
        $reservation = $this->sejour();
        $facture = $this->factureDuSejour($reservation);
        $this->demander($reservation)->assertCreated();
        $extension = StayExtension::sole();

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/extensions/{$extension->id}/approve", ['admin_notes' => 'Ménage prévu le matin'])
            ->assertOk()
            ->assertJsonPath('extension.status', StayExtension::STATUS_AWAITING_PAYMENT);
        $mail = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email))->sole();
        $this->assertStringContainsString('Message de l&#039;équipe :</strong> Ménage prévu le matin', $mail->render());

        // Les nuits sont retenues : personne d'autre ne peut les reserver.
        $this->assertFalse($this->room->isAvailableForDates(
            $extension->previous_check_out->toDateString(),
            $extension->requested_check_out->toDateString()
        ));

        // La fenetre FeexPay est preparee (montant de la prolongation)...
        config(['feexpay.mode' => 'LIVE', 'feexpay.base_url' => 'https://api-v2.feexpay.me']);
        $prepared = $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/extensions/{$extension->id}/payments")
            ->assertCreated()
            ->assertJsonPath('feexpay.amount', $extension->amount);
        $paymentId = $prepared->json('payment.id');

        // ... le client paie dans la fenetre FeexPay, puis le serveur verifie aupres de FeexPay.
        Http::fake([
            'https://api-v2.feexpay.me/api/transactions/public/single/status/*' => Http::response([
                'reference' => 'ext-1',
                'status' => 'SUCCESSFUL',
                'amount' => $extension->amount,
                'callback_info' => ['manoir_payment' => Payment::findOrFail($paymentId)->transaction_id],
            ]),
        ]);

        $this->actingAsJwt($this->client)
            ->postJson("/api/payments/{$paymentId}/verify", ['transaction_id' => 'ext-1'])
            ->assertOk()
            ->assertJsonPath('extension_status', StayExtension::STATUS_PAID)
            ->assertJsonPath('voucher.id', $facture->id);

        $reservation->refresh();
        $this->assertTrue($reservation->check_out->isSameDay($extension->requested_check_out));
        $this->assertSame(120000 + $extension->amount, $reservation->stay_amount);

        // Pas de nouvelle facture : celle du sejour porte le montant cumule.
        $this->assertSame($facture->id, StayVoucher::sole()->id);
        $this->assertSame(120000 + $extension->amount, $facture->fresh()->amount);
        $this->assertSame($facture->number, Payment::findOrFail($paymentId)->invoice_number);

        // L'administration est prevenue du paiement de la prolongation.
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && $mail->title === 'Prolongation payée');
    }

    public function test_la_facture_du_sejour_ajoute_une_ligne_par_prolongation_payee(): void
    {
        $this->travelTo('2026-12-10 10:00:00');

        // Sejour du 8 au 12 (4 nuits a 30 000), prolonge au 14 puis au 15.
        $reservation = $this->sejour();
        foreach ([['2026-12-12', '2026-12-14', 2], ['2026-12-14', '2026-12-15', 1]] as [$ancienDepart, $nouveauDepart, $nuits]) {
            StayExtension::create([
                'reservation_id' => $reservation->id,
                'user_id' => $this->client->id,
                'previous_check_out' => $ancienDepart,
                'requested_check_out' => $nouveauDepart,
                'nights' => $nuits,
                'price_per_night' => 30000,
                'amount' => $nuits * 30000,
                'status' => StayExtension::STATUS_PAID,
                'paid_at' => now(),
            ]);
        }
        $reservation->update(['check_out' => '2026-12-15', 'stay_amount' => 210000]);
        $bon = $this->factureDuSejour($reservation);
        $bon->update(['amount' => 210000]);
        $recu = [];
        View::composer('invoices.reservation', function (ViewContract $view) use (&$recu): void {
            $recu = $view->getData();
        });

        $this->actingAsJwt($this->client)->get("/api/vouchers/{$bon->id}/pdf")->assertOk();

        // Le sejour initial garde ses 4 nuits a 30 000, puis une ligne par prolongation.
        $this->assertSame([4, 2, 1], array_column($recu['lines'], 'quantity'));
        $this->assertSame([30000, 30000, 30000], array_column($recu['lines'], 'unit_price'));
        $this->assertSame([120000, 60000, 30000], array_column($recu['lines'], 'amount'));
        $this->assertSame(7, $recu['quantity']);
        $this->assertSame(210000, $recu['amount']);
        $this->assertSame('2026-12-08', $recu['periodStart']->toDateString());
        $this->assertSame('2026-12-15', $recu['periodEnd']->toDateString());
    }

    public function test_le_client_annule_sa_demande_et_l_administration_est_prevenue(): void
    {
        $reservation = $this->sejour();
        $this->demander($reservation)->assertCreated();
        $extension = StayExtension::sole();

        $this->actingAsJwt($this->client)
            ->postJson("/api/extensions/{$extension->id}/cancel")
            ->assertOk()
            ->assertJsonPath('extension.status', StayExtension::STATUS_CANCELLED);

        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && str_contains($mail->mailSubject, 'Prolongation annulée'));
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email)
            && $mail->title === 'Votre prolongation est annulée');

        // Une nouvelle demande redevient possible.
        $this->demander($reservation, 3)->assertCreated();
    }

    public function test_apres_une_prolongation_payee_il_faut_attendre_le_lendemain_pour_la_suivante(): void
    {
        $reservation = $this->sejour();
        StayExtension::factory()->forReservation($reservation)->create([
            'status' => StayExtension::STATUS_PAID, 'paid_at' => now(),
        ]);

        $this->demander($reservation)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Votre séjour vient d\'être prolongé. Vous pourrez demander une nouvelle prolongation à partir du '.now()->addDay()->format('d/m/Y').'.');

        $this->travelTo(now()->addDay()->startOfDay());
        $this->demander($reservation)->assertCreated();
    }

    public function test_une_prolongation_annulee_ou_refusee_peut_etre_redemandee_le_jour_meme(): void
    {
        $reservation = $this->sejour();
        foreach ([StayExtension::STATUS_CANCELLED, StayExtension::STATUS_REJECTED] as $status) {
            StayExtension::factory()->forReservation($reservation)->create(['status' => $status, 'processed_at' => now()]);
        }

        $this->demander($reservation)->assertCreated();
    }

    private function modifier(StayExtension $extension, string $date, ?User $client = null): TestResponse
    {
        return $this->actingAsJwt($client ?? $this->client)
            ->putJson("/api/extensions/{$extension->id}", ['new_check_out' => $date]);
    }

    public function test_le_client_modifie_sa_demande_en_attente_et_l_administration_est_prevenue(): void
    {
        $reservation = $this->sejour();
        $this->demander($reservation)->assertCreated();
        $extension = StayExtension::sole();
        $date = $reservation->check_out->copy()->addDays(4)->toDateString();

        $this->modifier($extension, $date)
            ->assertOk()
            ->assertJsonPath('extension.nights', 4)
            ->assertJsonPath('extension.status', StayExtension::STATUS_PENDING);

        $extension = StayExtension::sole();
        $this->assertSame($date, $extension->requested_check_out->toDateString());
        $this->assertSame(4 * (int) $this->room->base_price, $extension->amount);

        // Renvoyer la meme date ne renvoie pas de mail.
        $this->modifier($extension, $date)->assertOk();
        Mail::assertSent(ManoirNotificationMail::class, 2);
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && $mail->title === 'Demande de prolongation modifiée');

        // Une seconde modification est enregistree, sans nouveau mail.
        $this->modifier($extension, $reservation->check_out->copy()->addDays(3)->toDateString())
            ->assertOk()
            ->assertJsonPath('extension.nights', 3);
        Mail::assertSent(ManoirNotificationMail::class, 2);
    }

    public function test_une_demande_deja_traitee_ne_peut_plus_etre_modifiee(): void
    {
        $reservation = $this->sejour();
        $date = $reservation->check_out->copy()->addDays(4)->toDateString();

        foreach (array_diff(StayExtension::STATUSES, [StayExtension::STATUS_PENDING]) as $status) {
            $extension = StayExtension::factory()->forReservation($reservation)->create(['status' => $status]);

            $this->modifier($extension, $date)->assertStatus(422);

            $this->assertEquals($extension->fresh()->requested_check_out, $extension->requested_check_out);
        }
    }

    public function test_la_modification_respecte_les_memes_regles_que_la_demande(): void
    {
        $reservation = $this->sejour();
        $this->demander($reservation)->assertCreated();
        $extension = StayExtension::sole();
        Reservation::create([
            'user_id' => User::factory()->create()->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => $reservation->check_out->copy()->addDays(3)->toDateString(),
            'check_out' => $reservation->check_out->copy()->addDays(6)->toDateString(),
            'guests' => 1, 'total_price' => 1, 'stay_amount' => 1, 'status' => 'SEJOUR_PAYE',
        ]);
        $jour = fn (int $n) => $reservation->check_out->copy()->addDays($n)->toDateString();

        $this->modifier($extension, $jour(4))->assertStatus(422); // nuit deja louee
        $this->modifier($extension, $jour(0))->assertStatus(422); // depart actuel
        $this->modifier($extension, $jour(3), User::factory()->create())->assertNotFound();
        $this->assertSame(2, $extension->fresh()->nights);

        $this->modifier($extension, $jour(3))->assertOk();
    }

    public function test_une_prolongation_validee_mais_non_payee_peut_etre_annulee(): void
    {
        $reservation = $this->sejour();
        $this->demander($reservation)->assertCreated();
        $extension = StayExtension::sole();
        $this->actingAsJwt($this->admin)->postJson("/api/admin/extensions/{$extension->id}/approve")->assertOk();

        $this->actingAsJwt($this->client)
            ->postJson("/api/extensions/{$extension->id}/cancel")
            ->assertOk();

        // Les nuits retenues sont liberees.
        $this->assertTrue($this->room->isAvailableForDates(
            $extension->previous_check_out->toDateString(),
            $extension->requested_check_out->toDateString(),
            $reservation->id
        ));
    }

    public function test_une_prolongation_payee_ou_refusee_ne_peut_pas_etre_annulee(): void
    {
        $reservation = $this->sejour();

        foreach ([StayExtension::STATUS_PAID, StayExtension::STATUS_REJECTED] as $status) {
            $extension = StayExtension::factory()->forReservation($reservation)->create(['status' => $status]);

            $this->actingAsJwt($this->client)
                ->postJson("/api/extensions/{$extension->id}/cancel")
                ->assertStatus(422);

            $this->assertSame($status, $extension->fresh()->status);
        }
    }

    public function test_un_client_ne_peut_pas_annuler_la_prolongation_d_un_autre(): void
    {
        $reservation = $this->sejour();
        $this->demander($reservation)->assertCreated();

        $this->actingAsJwt(User::factory()->create())
            ->postJson('/api/extensions/'.StayExtension::sole()->id.'/cancel')
            ->assertNotFound();

        $this->assertSame(StayExtension::STATUS_PENDING, StayExtension::sole()->status);
    }

    public function test_le_refus_previent_le_client(): void
    {
        $reservation = $this->sejour();
        $this->demander($reservation)->assertCreated();
        $extension = StayExtension::sole();

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/extensions/{$extension->id}/reject", ['admin_notes' => 'Appartement reserve'])
            ->assertOk();

        $this->assertSame(StayExtension::STATUS_REJECTED, $extension->fresh()->status);
        $mail = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email))->sole();
        $this->assertStringContainsString('Motif :</strong> Appartement reserve', $mail->render());
    }

    public function test_un_client_ne_peut_pas_prolonger_le_sejour_d_un_autre(): void
    {
        $reservation = $this->sejour();
        $intrus = User::factory()->create();

        $this->actingAsJwt($intrus)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$reservation->id}/extensions", ['new_check_out' => now()->addDays(5)->toDateString()])
            ->assertNotFound();
    }

    public function test_les_demandes_de_prolongation_sont_filtrables_par_statut(): void
    {
        $reservation = $this->sejour();
        $this->demander($reservation)->assertCreated();
        StayExtension::factory()->forReservation($this->sejour())->create(['status' => StayExtension::STATUS_REJECTED]);

        $this->actingAsJwt($this->admin)
            ->getJson('/api/admin/extensions?status=EN_ATTENTE')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.reservation_id', $reservation->id);
    }
}
