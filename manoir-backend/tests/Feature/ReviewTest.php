<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Avis : seul un client ayant sejourne dans l'appartement peut le noter,
 * un avis par sejour, publie sur la page de l'appartement et moderable.
 */
class ReviewTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['mail.admin_notification_address' => 'admin@manoir.test']);
        $this->room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create(['name' => 'awa kone diallo']);
    }

    private function sejour(string $status = 'LIBEREE', int $arriveeIlYA = 5, int $departIlYA = 2): Reservation
    {
        return Reservation::create([
            'user_id' => $this->client->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => now()->subDays($arriveeIlYA)->toDateString(),
            'check_out' => now()->subDays($departIlYA)->toDateString(),
            'guests' => 1,
            'total_price' => 90000,
            'stay_amount' => 90000,
            'status' => $status,
        ]);
    }

    private function noter(Reservation $reservation, array $data = [], ?User $user = null): TestResponse
    {
        return $this->actingAsJwt($user ?? $this->client)
            ->putJson("/api/reservations/{$reservation->id}/review", array_merge([
                'rating' => 5,
                'comment' => 'Appartement très propre et accueil chaleureux.',
            ], $data));
    }

    public function test_un_client_note_son_sejour_termine_et_l_administration_est_prevenue(): void
    {
        $reservation = $this->sejour();

        $this->noter($reservation)
            ->assertCreated()
            ->assertJsonPath('review.rating', 5);

        $review = Review::sole();
        $this->assertSame($this->room->id, $review->room_id);
        $this->assertSame($this->client->id, $review->user_id);
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('admin@manoir.test')
            && $mail->title === 'Nouvel avis client');
    }

    public function test_un_sejour_paye_dont_le_depart_est_passe_peut_etre_note(): void
    {
        // Le statut passe a LIBEREE automatiquement avant la verification.
        $this->noter($this->sejour('SEJOUR_PAYE'))->assertCreated();
    }

    public function test_un_sejour_non_termine_ou_non_effectue_ne_peut_pas_etre_note(): void
    {
        $enCours = $this->sejour('SEJOUR_PAYE', arriveeIlYA: 1, departIlYA: -2);
        $this->noter($enCours)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Vous pourrez donner votre avis une fois votre séjour terminé.');

        foreach (['EN_ATTENTE', 'ANNULEE', 'REFUSEE', 'EXPIREE'] as $status) {
            $this->noter($this->sejour($status))->assertStatus(422);
        }

        $this->assertSame(0, Review::count());
    }

    public function test_un_client_ne_peut_pas_noter_le_sejour_d_un_autre(): void
    {
        $this->noter($this->sejour(), user: User::factory()->create())->assertNotFound();

        $this->assertSame(0, Review::count());
    }

    public function test_un_seul_avis_par_sejour_le_second_envoi_le_modifie(): void
    {
        $reservation = $this->sejour();

        $this->noter($reservation)->assertCreated();
        $this->noter($reservation, ['rating' => 3, 'comment' => 'Bien, mais un peu de bruit le soir.'])
            ->assertOk()
            ->assertJsonPath('message', 'Votre avis a été modifié.');

        $review = Review::sole();
        $this->assertSame(3, $review->rating);
        // L'administration n'est prevenue qu'une fois.
        Mail::assertSent(ManoirNotificationMail::class, 1);
    }

    public function test_la_note_et_le_commentaire_sont_valides(): void
    {
        $reservation = $this->sejour();

        $this->noter($reservation, ['rating' => 0])->assertJsonValidationErrors('rating');
        $this->noter($reservation, ['rating' => 6])->assertJsonValidationErrors('rating');
        $this->noter($reservation, ['comment' => 'Bien'])->assertJsonValidationErrors('comment');
        $this->noter($reservation, ['comment' => str_repeat('a', 1001)])->assertJsonValidationErrors('comment');
    }

    public function test_la_page_de_l_appartement_affiche_les_avis_visibles_et_la_moyenne(): void
    {
        Review::factory()->forReservation($this->sejour())->create(['rating' => 5, 'comment' => 'Parfait.']);
        Review::factory()->forReservation($this->sejour())->create(['rating' => 4, 'comment' => 'Très bien.']);
        Review::factory()->forReservation($this->sejour())->hidden()->create(['rating' => 1, 'comment' => 'Masqué.']);

        $response = $this->getJson("/api/rooms/{$this->room->slug}/reviews")
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('average', 4.5)
            ->assertJsonPath('distribution', [
                ['rating' => 5, 'count' => 1],
                ['rating' => 4, 'count' => 1],
                ['rating' => 3, 'count' => 0],
                ['rating' => 2, 'count' => 0],
                ['rating' => 1, 'count' => 0],
            ])
            ->assertJsonCount(2, 'reviews');

        // Seuls le prenom, l'initiale du nom et le pays sont publies.
        $this->assertSame('Awa K.', $response->json('reviews.0.author'));
        $this->assertSame('BJ', $response->json('reviews.0.country'));
        $this->assertArrayNotHasKey('user_id', $response->json('reviews.0'));
        $this->assertStringNotContainsString($this->client->email, $response->getContent());
    }

    public function test_la_liste_des_reservations_indique_si_le_sejour_peut_etre_note(): void
    {
        $termine = $this->sejour();
        $aVenir = $this->sejour('SEJOUR_PAYE', arriveeIlYA: -5, departIlYA: -7);

        $reservations = collect($this->actingAsJwt($this->client)->getJson('/api/reservations')->assertOk()->json())
            ->keyBy('id');

        $this->assertTrue($reservations[$termine->id]['can_review']);
        $this->assertFalse($reservations[$aVenir->id]['can_review']);
    }

    public function test_l_administration_masque_puis_republie_un_avis(): void
    {
        $admin = User::factory()->admin()->create();
        $review = Review::factory()->forReservation($this->sejour())->create();

        $this->actingAsJwt($admin)->postJson("/api/admin/reviews/{$review->id}/hide")->assertOk();
        $this->assertNotNull($review->fresh()->hidden_at);
        $this->getJson("/api/rooms/{$this->room->slug}/reviews")->assertJsonPath('count', 0);

        $this->actingAsJwt($admin)
            ->getJson('/api/admin/reviews?status=MASQUE')
            ->assertOk()
            ->assertJsonPath('total', 1);

        $this->actingAsJwt($admin)->postJson("/api/admin/reviews/{$review->id}/publish")->assertOk();
        $this->assertNull($review->fresh()->hidden_at);
        $this->getJson("/api/rooms/{$this->room->slug}/reviews")->assertJsonPath('count', 1);
    }

    public function test_un_client_ne_peut_pas_moderer_les_avis(): void
    {
        $review = Review::factory()->forReservation($this->sejour())->create();

        $this->actingAsJwt($this->client)
            ->postJson("/api/admin/reviews/{$review->id}/hide")
            ->assertNotFound();

        $this->assertNull($review->fresh()->hidden_at);
    }
}
