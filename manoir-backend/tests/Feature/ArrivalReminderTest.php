<?php

namespace Tests\Feature;

use App\Contracts\Services\WhatsAppMessenger;
use App\Mail\ArrivalReminder;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\WhatsAppMessengers\MetaWhatsAppMessenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Un seul rappel, 2 jours avant l'arrivee, pour les sejours reserves a l'avance. */
class ArrivalReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::preventStrayRequests();
    }

    private function sejour(int $arriveeDans, int $reserveIlYA, string $statut = 'SEJOUR_PAYE', int $payeIlYA = 1): Reservation
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();
        $reservation = Reservation::create([
            'user_id' => User::factory()->create(['name' => 'Awa Kone', 'phone' => '+2290191000000'])->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays($arriveeDans)->toDateString(),
            'check_out' => now()->addDays($arriveeDans + 2)->toDateString(),
            'guests' => 1,
            'total_price' => 60000,
            'stay_amount' => 60000,
            'status' => $statut,
            'stay_paid_at' => now()->subDays($payeIlYA),
        ]);
        $reservation->forceFill(['created_at' => now()->subDays($reserveIlYA)])->save();

        return $reservation;
    }

    private function activerWhatsApp(): void
    {
        config(['services.whatsapp.token' => 'jeton-test', 'services.whatsapp.phone_number_id' => '12345']);
        $this->app->bind(WhatsAppMessenger::class, MetaWhatsAppMessenger::class);
    }

    public function test_le_client_recoit_un_seul_rappel_deux_jours_avant_son_arrivee(): void
    {
        $reservation = $this->sejour(arriveeDans: 2, reserveIlYA: 5);

        $this->artisan('reservations:remind-arrivals')->assertSuccessful();
        $this->artisan('reservations:remind-arrivals')->assertSuccessful();

        Mail::assertSentCount(1);
        Mail::assertSent(ArrivalReminder::class, fn (ArrivalReminder $mail) => $mail->hasTo($reservation->user->email)
            && str_contains($mail->render(), $reservation->check_in->format('d/m/Y'))
            && str_contains($mail->render(), '14:00'));
        $this->assertDatabaseHas('notifications', ['reservation_id' => $reservation->id, 'type' => 'arrival_reminder']);
    }

    public function test_une_reservation_faite_quatre_jours_avant_recoit_le_rappel(): void
    {
        $this->sejour(arriveeDans: 2, reserveIlYA: 2);

        $this->artisan('reservations:remind-arrivals');

        Mail::assertSentCount(1);
    }

    /**
     * @return array<string, array{int, int, string, int}>
     */
    public static function sansRappel(): array
    {
        return [
            'reservation de derniere minute' => [2, 1, 'SEJOUR_PAYE', 1],
            'arrivee encore lointaine' => [3, 10, 'SEJOUR_PAYE', 1],
            'arrivee aujourd\'hui' => [0, 10, 'SEJOUR_PAYE', 1],
            'sejour paye aujourd\'hui' => [2, 10, 'SEJOUR_PAYE', 0],
            'sejour annule' => [2, 10, 'ANNULEE', 1],
            'sejour non paye' => [2, 10, 'VALIDEE_PAIEMENT_REQUIS', 1],
        ];
    }

    #[DataProvider('sansRappel')]
    public function test_aucun_rappel_inutile_ne_part(int $arriveeDans, int $reserveIlYA, string $statut, int $payeIlYA): void
    {
        $this->sejour($arriveeDans, $reserveIlYA, $statut, $payeIlYA);

        $this->artisan('reservations:remind-arrivals')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_le_rappel_part_aussi_par_whatsapp_une_fois_configure(): void
    {
        $this->activerWhatsApp();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $reservation = $this->sejour(arriveeDans: 2, reserveIlYA: 5);

        $this->artisan('reservations:remind-arrivals')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/12345/messages')
            && $request->hasHeader('Authorization', 'Bearer jeton-test')
            && $request['to'] === '2290191000000'
            && $request['template']['name'] === 'rappel_arrivee'
            && array_column($request['template']['components'][0]['parameters'], 'text') === [
                'Awa Kone', $reservation->check_in->format('d/m/Y'), '14:00', $reservation->room->name,
            ]);
    }

    public function test_une_panne_de_whatsapp_n_empeche_pas_les_mails(): void
    {
        $this->activerWhatsApp();
        Http::fakeSequence()->push(['error' => ['code' => 131026]], 400)->pushFailedConnection();
        $this->sejour(arriveeDans: 2, reserveIlYA: 5);
        $this->sejour(arriveeDans: 1, reserveIlYA: 7);

        $this->artisan('reservations:remind-arrivals')->assertSuccessful();

        Mail::assertSentCount(2);
        Http::assertSentCount(2);
    }

    public function test_sans_cle_whatsapp_rien_ne_part_vers_meta(): void
    {
        $this->app->bind(WhatsAppMessenger::class, MetaWhatsAppMessenger::class);
        config(['services.whatsapp.token' => null]);
        $this->sejour(arriveeDans: 2, reserveIlYA: 5);

        $this->artisan('reservations:remind-arrivals')->assertSuccessful();

        Http::assertNothingSent();
        Mail::assertSentCount(1);
    }
}
