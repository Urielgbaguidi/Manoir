<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Ajout de photos et de videos par l'administration.
 */
class MediaUploadTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  class-string<Room|RoomCategory>  $model
     */
    #[TestWith([Room::class, 'rooms'])]
    #[TestWith([RoomCategory::class, 'room-categories'])]
    public function test_une_photo_ajoutee_n_efface_pas_celle_envoyee_au_meme_moment(string $model, string $route): void
    {
        Storage::fake('public');
        $cible = $model::query()->firstOrFail();
        $adresse = "/api/admin/{$route}/".($cible instanceof Room ? $cible->id : $cible->slug).'/media';
        $this->actingAsJwt(User::factory()->admin()->create());

        // L'autre envoi se termine juste apres la premiere lecture.
        $done = false;
        $model::retrieved(function ($row) use (&$done): void {
            if (! $done) {
                $done = true;
                DB::table($row->getTable())->where('id', $row->getKey())->update(['images' => json_encode(['autre.jpg'])]);
            }
        });

        $url = $this->post($adresse, ['kind' => 'images', 'file' => UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('url');

        $this->assertSame(['autre.jpg', $url], $cible->fresh()->images);
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }
}
