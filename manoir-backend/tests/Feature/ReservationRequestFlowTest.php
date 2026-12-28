<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Demande gratuite -> validation admin -> paiement. Idempotence de la
 * soumission. Filtres de l'administration.
 */
class ReservationRequestFlowTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private User $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create();
        $this->admin = User::factory()->admin()->create(['email' => 'admin@manoir.test']);
    }

    /**
     * @return array<string, mixed>
     */
    private function demande(int $inDays = 20, int $nights = 2): array
    {
        return [
            'category_type' => $this->room->type,
            'room_id' => $this->room->id,
            'check_in' => now()->addDays($inDays)->toDateString(),
            'check_out' => now()->addDays($inDays + $nights)->toDateString(),
            'guests' => 1,
        ];
    }

    public function test_une_demande_est_gratuite_en_attente_et_previent_l_admin(): void
    {
        Mail::fake();

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson('/api/reservations', $this->demande())
            ->assertCreated()
            ->assertJsonPath('reservation.status', 'EN_ATTENTE');

        $reservation = Reservation::sole();
        $this->assertNull($reservation->payment_deadline);
        $this->assertSame(0, $reservation->payments()->count());
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && $mail->details['Type de demande'] === 'Réservation');
    }

    private function reservationExistante(string $status, int $arriveeDans = 5, int $nuits = 2, ?Room $room = null): Reservation
    {
        $room ??= $this->room;

        return Reservation::create([
            'user_id' => $this->client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays($arriveeDans)->toDateString(),
            'check_out' => now()->addDays($arriveeDans + $nuits)->toDateString(),
            'guests' => 1,
            'total_price' => 60000,
            'stay_amount' => 60000,
            'status' => $status,
            'payment_deadline' => $status === 'VALIDEE_PAIEMENT_REQUIS' ? now()->addHours(12) : null,
        ]);
    }

    public function test_une_seconde_demande_sur_le_meme_appartement_est_refusee_tant_que_la_premiere_vit(): void
    {
        Mail::fake();

        foreach (['EN_ATTENTE', 'VALIDEE_PAIEMENT_REQUIS', 'SEJOUR_PAYE', 'CONFIRMEE'] as $status) {
            $existante = $this->reservationExistante($status);

            $this->actingAsJwt($this->client)
                ->withIdempotencyKey()
                ->postJson('/api/reservations', $this->demande(40))
                ->assertStatus(409)
                ->assertJsonPath('existing_reservation_id', $existante->id)
                ->assertJsonPath('existing_reservation_status', $status);

            $existante->delete();
        }

        $this->assertSame(0, Reservation::count());
        Mail::assertNothingSent();
    }

    public function test_le_message_explique_quoi_faire_selon_la_reservation_existante(): void
    {
        $this->reservationExistante('SEJOUR_PAYE');

        $message = $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson('/api/reservations', $this->demande(40))
            ->assertStatus(409)
            ->json('message');

        $this->assertStringContainsString('Vous avez déjà un séjour réservé dans cet appartement', $message);
        $this->assertStringContainsString('prolongation', $message);
    }

    public function test_une_nouvelle_demande_est_possible_apres_un_sejour_termine_annule_ou_expire(): void
    {
        Mail::fake();

        foreach (['LIBEREE', 'ANNULEE', 'EXPIREE', 'REFUSEE', 'REMBOURSEE'] as $status) {
            $this->reservationExistante($status, arriveeDans: -10);
        }

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson('/api/reservations', $this->demande(40))
            ->assertCreated();
    }

    public function test_un_sejour_paye_dont_le_depart_est_passe_ne_bloque_plus(): void
    {
        Mail::fake();
        // Passe a LIBEREE automatiquement avant la verification.
        $this->reservationExistante('SEJOUR_PAYE', arriveeDans: -5, nuits: 3);

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson('/api/reservations', $this->demande(40))
            ->assertCreated();
    }

    public function test_une_demande_sur_un_autre_appartement_reste_possible(): void
    {
        Mail::fake();
        $autre = Room::where('apartment_number', '!=', $this->room->apartment_number)
            ->whereNotNull('apartment_number')
            ->firstOrFail();
        $this->reservationExistante('SEJOUR_PAYE', room: $autre);

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson('/api/reservations', $this->demande(40))
            ->assertCreated();
    }

    public function test_un_autre_client_peut_demander_le_meme_appartement(): void
    {
        Mail::fake();
        $this->reservationExistante('EN_ATTENTE');

        $this->actingAsJwt(User::factory()->create())
            ->withIdempotencyKey()
            ->postJson('/api/reservations', $this->demande(40))
            ->assertCreated();
    }

    /**
     * @return array<string, mixed>
     */
    private function modification(int $arriveeDans = 30, int $nuits = 3, int $voyageurs = 1): array
    {
        return [
            'check_in' => now()->addDays($arriveeDans)->toDateString(),
            'check_out' => now()->addDays($arriveeDans + $nuits)->toDateString(),
            'guests' => $voyageurs,
            'special_requests' => 'Arrivée tardive vers 22 h',
        ];
    }

    public function test_un_appartement_occupe_reste_reservable_a_d_autres_dates(): void
    {
        Mail::fake();
        $this->reservationExistante('SEJOUR_PAYE', arriveeDans: -1, nuits: 4);
        $demander = fn (array $demande) => $this->actingAsJwt(User::factory()->create())
            ->withIdempotencyKey()
            ->postJson('/api/reservations', $demande);

        // Deux jours avant le depart de l'occupant : ses nuits sont prises.
        $demander($this->demande(1))->assertUnprocessable();

        // Le jour meme de son depart : l'appartement est libre.
        $id = $demander($this->demande(3))->assertCreated()->json('reservation.id');
        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/reservations/{$id}/approve")
            ->assertOk()
            ->assertJsonPath('reservation.room_id', $this->room->id);

        $appartement = collect($this->actingAsJwt($this->admin)->getJson('/api/admin/rooms')->assertOk()->json())
            ->firstWhere('id', $this->room->id);
        $this->assertSame(['available', 'occupied'], [$appartement['status'], $appartement['availability']['status']]);
    }

    public function test_une_demande_en_attente_peut_etre_modifiee_et_l_administration_est_prevenue(): void
    {
        Mail::fake();
        $reservation = $this->reservationExistante('EN_ATTENTE');

        $this->actingAsJwt($this->client)
            ->putJson("/api/reservations/{$reservation->id}", $this->modification())
            ->assertOk()
            ->assertJsonPath('reservation.guests', 1);

        $reservation->refresh();
        $this->assertSame(now()->addDays(30)->toDateString(), $reservation->check_in->toDateString());
        $this->assertSame(now()->addDays(33)->toDateString(), $reservation->check_out->toDateString());
        $this->assertSame('Arrivée tardive vers 22 h', $reservation->special_requests);
        // Prix recalcule sur la nouvelle duree.
        $this->assertSame(3 * (int) $this->room->base_price, (int) $reservation->stay_amount);
        $this->assertSame('EN_ATTENTE', $reservation->status);
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && $mail->title === 'Demande de réservation modifiée');
    }

    public function test_modifier_en_boucle_n_envoie_qu_un_seul_mail(): void
    {
        Mail::fake();
        $reservation = $this->reservationExistante('EN_ATTENTE');
        $modifier = fn (array $donnees) => $this->actingAsJwt($this->client)
            ->putJson("/api/reservations/{$reservation->id}", $donnees)
            ->assertOk();

        $modifier($this->modification());
        // Rien de change, puis d'autres changements : enregistres, sans nouveau mail.
        $modifier($this->modification());
        $modifier($this->modification(nuits: 4));
        $modifier($this->modification(nuits: 5));

        $this->assertSame(now()->addDays(35)->toDateString(), $reservation->fresh()->check_out->toDateString());
        Mail::assertSentCount(1);
    }

    public function test_renvoyer_la_demande_sans_changement_n_envoie_pas_de_mail(): void
    {
        Mail::fake();
        $reservation = $this->reservationExistante('EN_ATTENTE');

        $this->actingAsJwt($this->client)->putJson("/api/reservations/{$reservation->id}", [
            'check_in' => $reservation->check_in->toDateString(),
            'check_out' => $reservation->check_out->toDateString(),
            'guests' => $reservation->guests,
            'special_requests' => $reservation->special_requests,
        ])->assertOk();

        Mail::assertNothingSent();
    }

    public function test_une_demande_deja_traitee_ne_peut_plus_etre_modifiee(): void
    {
        foreach (['VALIDEE_PAIEMENT_REQUIS', 'SEJOUR_PAYE', 'REFUSEE', 'ANNULEE'] as $status) {
            $reservation = $this->reservationExistante($status);

            $this->actingAsJwt($this->client)
                ->putJson("/api/reservations/{$reservation->id}", $this->modification())
                ->assertStatus(422);

            $this->assertSame(now()->addDays(5)->toDateString(), $reservation->fresh()->check_in->toDateString());
        }
    }

    public function test_le_nombre_de_voyageurs_est_controle_cote_serveur(): void
    {
        Mail::fake();
        $existante = $this->reservationExistante('EN_ATTENTE', room: Room::where('apartment_number', 2)->firstOrFail());

        // Requete forgee : le navigateur n'est jamais cru.
        foreach ([0, -1, 11, '1.5', 'abc', null, ''] as $valeur) {
            $this->actingAsJwt($this->client)
                ->withIdempotencyKey()
                ->postJson('/api/reservations', ['guests' => $valeur] + $this->demande())
                ->assertStatus(422)
                ->assertJsonValidationErrors('guests');

            $this->actingAsJwt($this->client)
                ->putJson("/api/reservations/{$existante->id}", ['guests' => $valeur] + $this->modification())
                ->assertStatus(422)
                ->assertJsonValidationErrors('guests');
        }

        $sansVoyageurs = $this->demande();
        unset($sansVoyageurs['guests']);
        $this->actingAsJwt($this->client)->withIdempotencyKey()
            ->postJson('/api/reservations', $sansVoyageurs)
            ->assertJsonValidationErrors('guests');

        $this->assertSame(1, Reservation::count());

        $this->actingAsJwt($this->client)->withIdempotencyKey()
            ->postJson('/api/reservations', ['guests' => 10] + $this->demande())
            ->assertCreated()
            ->assertJsonPath('reservation.guests', 10);
    }

    public function test_la_modification_refuse_des_dates_deja_prises_ou_trop_de_voyageurs(): void
    {
        $reservation = $this->reservationExistante('EN_ATTENTE');
        Reservation::create([
            'user_id' => User::factory()->create()->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => now()->addDays(30)->toDateString(),
            'check_out' => now()->addDays(34)->toDateString(),
            'guests' => 1, 'total_price' => 1, 'stay_amount' => 1, 'status' => 'SEJOUR_PAYE',
        ]);

        $this->actingAsJwt($this->client)
            ->putJson("/api/reservations/{$reservation->id}", $this->modification())
            ->assertStatus(422)
            ->assertJsonPath('message', 'L\'appartement n\'est pas disponible sur ces nouvelles dates. Essayez d\'autres dates.');

        $this->actingAsJwt($this->client)
            ->putJson("/api/reservations/{$reservation->id}", $this->modification(arriveeDans: 50, voyageurs: 20))
            ->assertStatus(422);

        $this->assertSame(now()->addDays(5)->toDateString(), $reservation->fresh()->check_in->toDateString());
    }

    public function test_un_client_ne_peut_pas_modifier_la_demande_d_un_autre(): void
    {
        $reservation = $this->reservationExistante('EN_ATTENTE');

        $this->actingAsJwt(User::factory()->create())
            ->putJson("/api/reservations/{$reservation->id}", $this->modification())
            ->assertNotFound();
    }

    public function test_deux_demandes_du_meme_jour_ont_chacune_leur_mail_et_leur_lien(): void
    {
        Mail::fake();

        foreach ([20, 30] as $inDays) {
            $this->actingAsJwt(User::factory()->create())
                ->withIdempotencyKey()
                ->postJson('/api/reservations', $this->demande($inDays))
                ->assertCreated();
        }

        [$first, $second] = Reservation::orderBy('id')->get()->all();
        // Meme jour de demande : meme reference MN+date.
        $this->assertSame($first->reference(), $second->reference());

        $mails = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test'))->values();
        $this->assertCount(2, $mails);

        // Chaque bouton « Voir la demande » ouvre SA demande...
        $this->assertStringEndsWith('id='.$first->id, $mails[0]->actionUrl);
        $this->assertStringEndsWith('id='.$second->id, $mails[1]->actionUrl);

        // ... et Gmail ne peut pas fusionner les deux mails en une conversation.
        $this->assertNotSame($mails[0]->mailSubject, $mails[1]->mailSubject);
        $this->assertNotSame(
            $mails[0]->headers()->text['X-Entity-Ref-ID'],
            $mails[1]->headers()->text['X-Entity-Ref-ID']
        );
    }

    public function test_l_envoi_du_mail_admin_qui_echoue_ne_bloque_pas_la_demande(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP indisponible'));

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson('/api/reservations', $this->demande())
            ->assertCreated();

        $this->assertSame(1, Reservation::count());
    }

    public function test_la_soumission_exige_une_cle_d_idempotence(): void
    {
        $this->actingAsJwt($this->client)
            ->postJson('/api/reservations', $this->demande())
            ->assertStatus(400);

        $this->assertSame(0, Reservation::count());
    }

    public function test_une_requete_rejouee_avec_la_meme_cle_ne_cree_qu_une_demande(): void
    {
        Mail::fake();
        $key = (string) Str::uuid();

        $premiere = $this->actingAsJwt($this->client)->withIdempotencyKey($key)->postJson('/api/reservations', $this->demande());
        $rejouee = $this->actingAsJwt($this->client)->withIdempotencyKey($key)->postJson('/api/reservations', $this->demande());

        $premiere->assertCreated();
        $rejouee->assertCreated()->assertJsonPath('reservation.id', $premiere->json('reservation.id'));
        $this->assertSame(1, Reservation::count());
        Mail::assertSentCount(1);
    }

    public function test_la_meme_cle_avec_un_autre_contenu_est_refusee(): void
    {
        Mail::fake();
        $key = (string) Str::uuid();

        $this->actingAsJwt($this->client)->withIdempotencyKey($key)->postJson('/api/reservations', $this->demande(20))->assertCreated();

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey($key)
            ->postJson('/api/reservations', $this->demande(40))
            ->assertStatus(422);

        $this->assertSame(1, Reservation::count());
    }

    /**
     * Deux requetes simultanees avec la meme cle : la seconde arrive pendant
     * que la premiere detient le verrou du package et recoit 409.
     */
    public function test_deux_requetes_simultanees_ne_creent_qu_une_demande(): void
    {
        Mail::fake();
        $key = (string) Str::uuid();
        $storageKey = hash('xxh128', implode('|', ['/api/reservations', 'POST', 'user:'.$this->client->id, 'Idempotency-Key', $key]));
        $lock = Cache::lock('idempotent-lock:'.$storageKey, 10);
        $this->assertTrue($lock->get());

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey($key)
            ->postJson('/api/reservations', $this->demande())
            ->assertStatus(409)
            ->assertHeader('Retry-After', '1');

        $lock->release();

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey($key)
            ->postJson('/api/reservations', $this->demande())
            ->assertCreated();

        $this->assertSame(1, Reservation::count());
    }

    public function test_le_client_ne_peut_pas_payer_avant_la_validation(): void
    {
        Http::preventStrayRequests();
        $reservation = $this->creerDemande();

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$reservation->id}/payments", [
                'payment_method' => 'mobile_money',
                'channel' => 'mtn',
                'phone_number' => '22997000000',
            ])
            ->assertStatus(422);

        $this->assertSame(0, $reservation->payments()->count());
    }

    public function test_la_validation_ouvre_le_paiement_et_previent_le_client(): void
    {
        Mail::fake();
        $reservation = $this->creerDemande();

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/reservations/{$reservation->id}/approve", ['admin_notes' => 'Arrivée possible dès 12 h'])
            ->assertOk()
            ->assertJsonPath('reservation.status', 'VALIDEE_PAIEMENT_REQUIS');

        $this->assertNotNull($reservation->fresh()->payment_deadline);
        $mail = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email)
            && str_contains($mail->mailSubject, 'validée'))->sole();
        $this->assertStringContainsString('Message de l&#039;équipe :</strong> Arrivée possible dès 12 h', $mail->render());
    }

    public function test_le_refus_previent_le_client(): void
    {
        Mail::fake();
        $reservation = $this->creerDemande();

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/reservations/{$reservation->id}/reject", ['admin_notes' => 'Complet'])
            ->assertOk();

        $this->assertSame('REFUSEE', $reservation->fresh()->status);
        $mail = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email))->sole();
        $this->assertStringContainsString('Motif :</strong> Complet', $mail->render());
    }

    public function test_un_client_ne_peut_pas_valider_une_demande(): void
    {
        $reservation = $this->creerDemande();

        $this->actingAsJwt($this->client)
            ->postJson("/api/admin/reservations/{$reservation->id}/approve")
            ->assertNotFound();

        $this->assertSame('EN_ATTENTE', $reservation->fresh()->status);
    }

    public function test_les_filtres_admin_par_statut_appartement_periode_et_client(): void
    {
        $autreRoom = Room::where('apartment_number', 2)->firstOrFail();
        $cible = $this->creerDemande(['check_in' => now()->addDays(10)->toDateString(), 'check_out' => now()->addDays(12)->toDateString()]);
        $this->creerDemande(['status' => 'REFUSEE']);
        $this->creerDemande(['room_id' => $autreRoom->id]);
        $autreClient = User::factory()->create(['name' => 'Zacharie Inconnu']);
        $this->creerDemande(['user_id' => $autreClient->id, 'check_in' => now()->addDays(60)->toDateString(), 'check_out' => now()->addDays(62)->toDateString()]);

        $this->actingAsJwt($this->admin);

        $this->getJson('/api/admin/reservations?status=REFUSEE')->assertJsonPath('total', 1);
        $this->getJson("/api/admin/reservations?room_id={$autreRoom->id}")->assertJsonPath('total', 1);
        $this->getJson('/api/admin/reservations?client=Zacharie')->assertJsonPath('total', 1);
        $this->getJson('/api/admin/reservations?date_from='.now()->addDays(9)->toDateString().'&date_to='.now()->addDays(11)->toDateString())
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $cible->id);
        $this->getJson('/api/admin/reservations?status=EN_ATTENTE,REFUSEE&per_page=2')
            ->assertJsonPath('total', 4)
            ->assertJsonCount(2, 'data');
    }

    public function test_un_filtre_invalide_est_refuse(): void
    {
        $this->actingAsJwt($this->admin)
            ->getJson('/api/admin/reservations?date_from=hier')
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_from');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function creerDemande(array $overrides = []): Reservation
    {
        return Reservation::create(array_merge([
            'user_id' => $this->client->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => now()->addDays(20)->toDateString(),
            'check_out' => now()->addDays(22)->toDateString(),
            'guests' => 1,
            'total_price' => 60000,
            'stay_amount' => 60000,
            'deposit_amount' => 0,
            'status' => 'EN_ATTENTE',
        ], $overrides));
    }
}
