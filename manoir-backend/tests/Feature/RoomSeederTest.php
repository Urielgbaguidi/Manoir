<?php

namespace Tests\Feature;

use App\Models\Room;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoomSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Les migrations creent deja les appartements : le seeder ne fait que completer. */
class RoomSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_fresh_installation_can_be_seeded(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(range(1, 8), Room::orderBy('apartment_number')->pluck('apartment_number')->all());
        $this->assertDatabaseHas('users', ['email' => 'client@test.com']);
    }

    public function test_it_adds_a_missing_apartment_without_changing_the_others(): void
    {
        Room::where('apartment_number', 3)->firstOrFail()->update(['name' => 'VIP Océan', 'base_price' => 55000]);
        Room::where('apartment_number', 5)->delete();

        $this->seed(RoomSeeder::class);
        $this->seed(RoomSeeder::class);

        $this->assertSame(8, Room::count());
        $this->assertDatabaseHas('rooms', ['apartment_number' => 3, 'name' => 'VIP Océan', 'base_price' => 55000]);
        $this->assertDatabaseHas('rooms', ['apartment_number' => 5, 'slug' => 'appartement-1ch-2']);
        $this->assertDatabaseCount('seasonal_prices', 9);
    }
}
