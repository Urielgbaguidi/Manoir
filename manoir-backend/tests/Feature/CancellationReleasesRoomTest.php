<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayExtension;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Annulation par le client : la periode doit se reliberer aussitot.
 *
 * Un appartement qui reste barre apres une annulation est une nuit perdue, et
 * personne ne s'en apercoit avant que le client suivant ne se voie refuser des
 * dates pourtant libres.
 */
class CancellationReleasesRoomTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::fake();

        $this->room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create();
    }

    private function reserver(string $arrivee, string $depart, string $statut): Reservation
    {
        return Reservation::create([
            'user_id' => $this->client->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => $arrivee,
            'check_out' => $depart,
            'guests' => 2,
            'total_price' => 30000,
            'stay_amount' => 30000,
            'deposit_amount' => 9000,
            'deposit_daily_rate' => 0,
            'status' => $statut,
            'payment_deadline' => now()->endOfDay(),
        ]);
    }

    public function test_annuler_relibere_l_appartement_sur_les_memes_dates(): void
    {
        $arrivee = now()->addDays(3)->toDateString();
        $depart = now()->addDays(5)->toDateString();

        // Acompte encaisse : c'est ce qui retient reellement l'appartement.
        $reservation = $this->reserver($arrivee, $depart, 'CONFIRMEE');

        $this->assertFalse($this->room->fresh()->isAvailableForDates($arrivee, $depart));

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel", ['reason' => 'Voyage reporte'])
            ->assertOk();

        $this->assertSame('ANNULEE', $reservation->fresh()->status);
        $this->assertTrue($this->room->fresh()->isAvailableForDates($arrivee, $depart));
    }

    public function test_l_annulation_d_une_demande_previent_l_administration_sans_mail_au_client(): void
    {
        config(['mail.admin_notification_address' => '']);
        $admin = User::factory()->admin()->create(['email' => 'admin@manoir.test']);
        $reservation = $this->reserver(
            now()->addDays(3)->toDateString(),
            now()->addDays(5)->toDateString(),
            'EN_ATTENTE'
        );

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel")
            ->assertOk();

        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($admin->email)
            && str_contains($mail->mailSubject, $reservation->fresh()->reference()));
        // Le client vient d'annuler sa propre demande : rien a lui apprendre.
        Mail::assertNotSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email));
    }

    public function test_une_reservation_validee_annulee_est_confirmee_au_client_par_mail(): void
    {
        $reservation = $this->reserver(
            now()->addDays(3)->toDateString(),
            now()->addDays(5)->toDateString(),
            'VALIDEE_PAIEMENT_REQUIS'
        );

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel")
            ->assertOk();

        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email));
    }

    public function test_une_reservation_pour_ce_soir_reste_annulable(): void
    {
        $reservation = $this->reserver(
            now()->toDateString(),
            now()->addDay()->toDateString(),
            'VALIDEE_PAIEMENT_REQUIS'
        );

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel")
            ->assertOk();

        $this->assertSame('ANNULEE', $reservation->fresh()->status);
        $this->assertTrue($this->room->fresh()->isAvailableForDates(
            now()->toDateString(),
            now()->addDay()->toDateString()
        ));
    }

    public function test_une_arrivee_passee_n_est_plus_annulable(): void
    {
        $reservation = $this->reserver(
            now()->subDays(2)->toDateString(),
            now()->addDay()->toDateString(),
            'CONFIRMEE'
        );

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel", ['reason' => 'Voyage reporte'])
            ->assertStatus(422);

        $this->assertSame('CONFIRMEE', $reservation->fresh()->status);
    }

    public function test_l_evenement_de_l_agenda_google_est_retire(): void
    {
        config([
            'calendar_sync.write.enabled' => true,
            'calendar_sync.write.credentials' => $this->cleFactice(),
            'calendar_sync.write.calendars' => [1 => 'appartement1@group.calendar.google.com'],
        ]);
        cache()->put('google-calendar:access-token', 'jeton-de-test', 600);

        $reservation = $this->reserver(
            now()->addDays(3)->toDateString(),
            now()->addDays(5)->toDateString(),
            'CONFIRMEE'
        );
        $reservation->forceFill(['google_event_id' => 'evt123'])->save();

        Http::fake(['www.googleapis.com/*' => Http::response('', 204)]);

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel", ['reason' => 'Voyage reporte'])
            ->assertOk();

        Http::assertSent(fn ($requete) => $requete->method() === 'DELETE'
            && str_contains($requete->url(), '/events/evt123'));

        $this->assertNull($reservation->fresh()->google_event_id);
    }

    private function sejourPaye(int $arriveeDans = 3): Reservation
    {
        $reservation = $this->reserver(
            now()->addDays($arriveeDans)->toDateString(),
            now()->addDays($arriveeDans + 2)->toDateString(),
            'SEJOUR_PAYE'
        );
        $reservation->update(['paid_at' => now(), 'stay_paid_at' => now()]);

        return $reservation;
    }

    public function test_annuler_un_sejour_paye_exige_un_motif(): void
    {
        $reservation = $this->sejourPaye();

        foreach ([[], ['reason' => '   '], ['reason' => 'non']] as $donnees) {
            $this->actingAs($this->client)
                ->postJson("/api/reservations/{$reservation->id}/cancel", $donnees)
                ->assertStatus(422)
                ->assertJsonValidationErrors('reason');
        }

        $this->assertSame('SEJOUR_PAYE', $reservation->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_le_motif_d_un_sejour_paye_est_envoye_a_l_administration_et_le_client_est_prevenu(): void
    {
        config(['mail.admin_notification_address' => 'admin@manoir.test']);
        $reservation = $this->sejourPaye();

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel", ['reason' => 'Mon vol a été annulé'])
            ->assertOk();

        $reservation->refresh();
        $this->assertSame('ANNULEE', $reservation->status);
        $this->assertSame('Mon vol a été annulé', $reservation->cancellation_reason);
        $this->assertTrue($this->room->fresh()->isAvailableForDates(
            $reservation->check_in->toDateString(),
            $reservation->check_out->toDateString()
        ));

        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && $mail->title === 'Un séjour payé a été annulé'
            && in_array(['label' => 'Motif du client', 'text' => 'Mon vol a été annulé'], $mail->paragraphs, true)
            && $mail->highlight['value'] === '30 000 FCFA');

        // Le client est prevenu, sans montant ni delai de remboursement promis.
        $mailClient = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email))->sole();
        $this->assertNull($mailClient->highlight);
        $this->assertStringContainsString('vous contactera pour la suite', implode(' ', $mailClient->paragraphs));
    }

    public function test_un_sejour_paye_en_cours_s_annule_avec_un_motif_envoye_a_l_administration(): void
    {
        config([
            'mail.admin_notification_address' => 'admin@manoir.test',
            'calendar_sync.write.enabled' => true,
            'calendar_sync.write.credentials' => $this->cleFactice(),
            'calendar_sync.write.calendars' => [1 => 'appartement1@group.calendar.google.com'],
        ]);
        cache()->put('google-calendar:access-token', 'jeton-de-test', 600);
        Http::fake(['www.googleapis.com/*' => Http::response('', 204)]);

        // Arrive hier, depart dans deux jours, avec une prolongation validee non payee.
        $reservation = $this->sejourPaye(arriveeDans: -1);
        $reservation->forceFill(['google_event_id' => 'evt-sejour'])->save();
        $this->assertSame('occupied', $this->room->fresh()->availabilitySummary()['status']);
        $prolongation = StayExtension::create([
            'reservation_id' => $reservation->id,
            'user_id' => $this->client->id,
            'previous_check_out' => $reservation->check_out->toDateString(),
            'requested_check_out' => $reservation->check_out->copy()->addDays(2)->toDateString(),
            'nights' => 2,
            'price_per_night' => 15000,
            'amount' => 30000,
            'status' => StayExtension::STATUS_AWAITING_PAYMENT,
            'payment_deadline' => now()->addHours(6),
        ]);

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel", ['reason' => 'Urgence familiale'])
            ->assertOk();

        $this->assertSame('ANNULEE', $reservation->fresh()->status);
        $this->assertSame(StayExtension::STATUS_CANCELLED, $prolongation->fresh()->status);
        // Les nuits restantes, prolongation comprise, se liberent des aujourd'hui.
        $this->assertTrue($this->room->fresh()->isAvailableForDates(
            now()->toDateString(),
            $prolongation->requested_check_out->toDateString()
        ));
        // Le repere « Occupe jusqu'au » disparait et l'agenda Google est libere.
        $this->assertSame('free', $this->room->fresh()->availabilitySummary()['status']);
        Http::assertSent(fn ($requete) => $requete->method() === 'DELETE'
            && str_contains($requete->url(), '/events/evt-sejour'));
        $this->assertNull($reservation->fresh()->google_event_id);

        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && $mail->title === 'Un séjour en cours a été annulé'
            && in_array(['label' => 'Motif du client', 'text' => 'Urgence familiale'], $mail->paragraphs, true));

        // Le libelle du motif est en gras dans le mail affiche.
        $mailAdmin = Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test'))->sole();
        $this->assertStringContainsString('Motif du client :</strong> Urgence familiale', $mailAdmin->render());

        // Le client a annule lui-meme sur place : pas de mail pour le lui dire.
        Mail::assertNotSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->client->email));
    }

    public function test_un_sejour_paye_en_cours_exige_aussi_un_motif(): void
    {
        $reservation = $this->sejourPaye(arriveeDans: 0);

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel")
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->assertSame('SEJOUR_PAYE', $reservation->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_un_sejour_qui_se_termine_aujourd_hui_n_est_plus_annulable(): void
    {
        $reservation = $this->reserver(now()->subDays(2)->toDateString(), now()->toDateString(), 'SEJOUR_PAYE');
        $reservation->update(['paid_at' => now(), 'stay_paid_at' => now()]);

        $this->actingAs($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel", ['reason' => 'Je pars plus tot'])
            ->assertStatus(422);

        $this->assertNotSame('ANNULEE', $reservation->fresh()->status);
    }

    private function cleFactice(): string
    {
        $chemin = storage_path('framework/testing/faux-compte-service.json');

        if (! is_dir(dirname($chemin))) {
            mkdir(dirname($chemin), 0777, true);
        }

        file_put_contents($chemin, json_encode([
            'client_email' => 'test@exemple.iam.gserviceaccount.com',
            'private_key' => '-- cle de test --',
        ]));

        return $chemin;
    }
}
