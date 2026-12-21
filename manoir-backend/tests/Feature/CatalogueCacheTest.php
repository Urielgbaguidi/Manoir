<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Review;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\RoomCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Catalogue garde en cache : moins de requetes, mais jamais un prix, un avis ou
 * une occupation depasses.
 */
class CatalogueCacheTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->room = Room::where('apartment_number', 1)->firstOrFail();
    }

    private function appartement(): array
    {
        return collect($this->getJson('/api/room-categories')->assertOk()->json())
            ->pluck('units')->collapse()->firstWhere('id', $this->room->id) ?? [];
    }

    private function requetes(string $table): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/room-categories')->assertOk();
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/from ["`]'.$table.'["`]/', $q['query']) === 1)->count();
    }

    private function avis(int $rating = 5, ?Room $room = null): Review
    {
        $room ??= $this->room;
        $client = User::factory()->create(['name' => 'Awa Kone']);
        $sejour = Reservation::create([
            'user_id' => $client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->subDays(5)->toDateString(),
            'check_out' => now()->subDays(2)->toDateString(),
            'guests' => 1,
            'total_price' => 90000,
            'stay_amount' => 90000,
            'status' => 'LIBEREE',
        ]);

        return Review::create([
            'reservation_id' => $sejour->id,
            'user_id' => $client->id,
            'room_id' => $room->id,
            'rating' => $rating,
            'comment' => 'Très bon séjour.',
        ]);
    }

    public function test_la_deuxieme_visite_ne_relit_pas_les_appartements(): void
    {
        $this->assertGreaterThan(0, $this->requetes('rooms'));
        $this->assertSame(0, $this->requetes('rooms'));
        $this->assertSame(0, $this->requetes('room_categories'));
    }

    public function test_l_occupation_de_tous_les_appartements_tient_en_une_requete(): void
    {
        $this->assertSame(1, $this->requetes('room_blocks'));
    }

    public function test_un_prix_modifie_s_affiche_aussitot(): void
    {
        $this->appartement();

        $this->room->update(['base_price' => 77000]);

        $this->assertSame(77000, $this->appartement()['base_price']);
    }

    public function test_un_appartement_retire_de_la_vente_disparait_aussitot(): void
    {
        $this->assertNotSame([], $this->appartement());

        $this->room->update(['status' => 'unavailable']);

        $this->assertSame([], $this->appartement());
    }

    public function test_un_nouveau_vip_s_affiche_au_catalogue_et_dans_l_administration_puis_disparait_une_fois_bloque(): void
    {
        $unites = fn (string $url): array => collect($this->getJson($url)->assertOk()->json())
            ->firstWhere('type', 'vip')['units'];
        $this->assertSame([3, 7], array_column($unites('/api/room-categories'), 'apartment_number'));

        $id = $this->actingAsJwt(User::factory()->admin()->create())
            ->postJson('/api/admin/rooms', [
                'name' => 'VIP 12',
                'description' => 'Nouvel appartement VIP.',
                'max_occupants' => 2,
                'apartment_number' => 12,
                'base_price' => 60000,
                'type' => 'vip',
            ])
            ->assertCreated()
            ->json('room.id');

        $this->assertSame([3, 7, 12], array_column($unites('/api/room-categories'), 'apartment_number'));
        $this->assertSame([3, 7, 12], array_column($unites('/api/admin/room-categories'), 'apartment_number'));

        $this->putJson("/api/admin/rooms/{$id}", ['status' => 'unavailable'])->assertOk();

        $this->assertSame([3, 7], array_column($unites('/api/room-categories'), 'apartment_number'));
        $this->assertSame([3, 7, 12], array_column($unites('/api/admin/room-categories'), 'apartment_number'));
    }

    public function test_une_categorie_modifiee_s_affiche_aussitot(): void
    {
        $category = RoomCategory::firstOrFail();
        $this->getJson("/api/room-categories/{$category->slug}")->assertOk();

        $category->update(['label' => 'Nouveau nom']);

        $this->getJson("/api/room-categories/{$category->slug}")->assertJsonPath('label', 'Nouveau nom');
        $this->getJson("/api/room-categories/{$category->type}")->assertJsonPath('label', 'Nouveau nom');
        $this->getJson('/api/room-categories/inconnue')->assertNotFound();
    }

    public function test_l_occupation_n_est_jamais_gardee_en_cache(): void
    {
        $this->assertSame('free', $this->appartement()['availability']['status']);

        $bloc = RoomBlock::create([
            'room_id' => $this->room->id,
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addDays(2)->toDateString(),
            'source' => RoomBlock::SOURCE_MANUAL,
        ]);
        $this->assertSame('occupied', $this->appartement()['availability']['status']);

        // Suppression en masse, sans evenement de modele, comme la synchronisation.
        RoomBlock::whereKey($bloc->id)->delete();
        $this->assertSame('free', $this->appartement()['availability']['status']);
    }

    public function test_l_occupation_d_un_appartement_ne_deteint_pas_sur_les_autres(): void
    {
        $autre = Room::where('apartment_number', 5)->firstOrFail();
        RoomBlock::create([
            'room_id' => $autre->id,
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addDays(2)->toDateString(),
            'source' => RoomBlock::SOURCE_MANUAL,
        ]);

        $resumes = Room::availabilitySummaries([$this->room->id => 'available', $autre->id => 'available', 999 => 'unavailable']);

        $this->assertSame('free', $resumes[$this->room->id]['status']);
        $this->assertSame('occupied', $resumes[$autre->id]['status']);
        $this->assertSame('unavailable', $resumes[999]['status']);
    }

    public function test_les_cartes_affichent_la_note_de_l_appartement_et_celle_de_la_categorie(): void
    {
        $autre = Room::where('apartment_number', 5)->firstOrFail();
        $categorie = fn (): array => $this->getJson("/api/room-categories/{$this->room->type}")->assertOk()->json();

        // Sans avis : aucune note, plutot qu'un zero.
        $this->assertNull($categorie()['score']);
        $this->assertNull($this->appartement()['score']);

        $masque = $this->avis(5);
        $this->avis(4);
        $this->avis(4, $autre);
        $this->assertEquals(['average' => 4.5, 'count' => 2], $this->appartement()['score']);
        $this->assertEquals(['average' => 4.3, 'count' => 3], $categorie()['score']);

        $masque->update(['hidden_at' => now()]);
        $this->assertEquals(['average' => 4, 'count' => 1], $this->appartement()['score']);
        $this->assertArrayNotHasKey('reviews_count', $this->appartement());
    }

    public function test_un_avis_publie_ou_masque_se_voit_aussitot(): void
    {
        $url = "/api/rooms/{$this->room->slug}/reviews";
        $this->getJson($url)->assertJsonPath('count', 0);

        $review = $this->avis();
        $this->getJson($url)->assertJsonPath('count', 1)->assertJsonPath('reviews.0.author', 'Awa K.');

        $review->forceFill(['hidden_at' => now()])->save();
        $this->getJson($url)->assertJsonPath('count', 0);
    }
}
