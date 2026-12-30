<?php

namespace Database\Seeders;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayExtension;
use App\Models\StayVoucher;
use App\Models\User;
use App\Services\ReservationNotificationService;
use App\Services\StayCalendarPublisher;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sejour fictif deja paye et commence depuis deux jours, pour essayer ce qui
 * n'est possible qu'en cours de sejour (annulation, prolongation, repere
 * « Occupe jusqu'au »).
 *
 *   php artisan db:seed --class=PaidStayUnderwaySeeder
 *
 * Client : SEED_CLIENT_EMAIL, sinon client@test.com. Avec SEED_WITH_EXTENSION=1,
 * une prolongation deja validee attend en plus le paiement du client.
 */
class PaidStayUnderwaySeeder extends Seeder
{
    public function run(StayCalendarPublisher $calendar): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('PaidStayUnderwaySeeder crée un séjour fictif : il est interdit en production.');
        }

        $email = env('SEED_CLIENT_EMAIL', 'client@test.com');
        $client = User::where('email', $email)->firstOrFail();

        $checkIn = now()->subDays(2)->startOfDay();
        $checkOut = now()->addDays(3)->startOfDay();

        $room = Room::orderBy('apartment_number')->get()->first(
            fn (Room $room) => Reservation::activeForUserAndRoom($client->id, $room->id) === null
                && $room->isAvailableForDates($checkIn->toDateString(), $checkOut->toDateString())
        ) ?? throw new RuntimeException('Aucun appartement libre sur ces dates.');

        $amount = (int) $room->base_price * (int) $checkIn->diffInDays($checkOut);
        $requestedAt = $checkIn->copy()->subDays(3)->setTime(10, 15);
        $approvedAt = $requestedAt->copy()->addHour();
        $paidAt = $approvedAt->copy()->addMinutes(20);

        $reservation = DB::transaction(function () use ($client, $room, $checkIn, $checkOut, $amount, $requestedAt, $approvedAt, $paidAt) {
            $reservation = new Reservation([
                'user_id' => $client->id,
                'room_id' => $room->id,
                'category_type' => $room->type,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'guests' => 1,
                'total_price' => $amount,
                'stay_amount' => $amount,
                'deposit_amount' => 0,
                'deposit_daily_rate' => 0,
                'status' => 'SEJOUR_PAYE',
                'approved_at' => $approvedAt,
                'payment_deadline' => $approvedAt->copy()->endOfDay(),
                'paid_at' => $paidAt,
                'stay_paid_at' => $paidAt,
            ]);
            $reservation->created_at = $requestedAt;
            $reservation->updated_at = $paidAt;
            $reservation->save();

            $transactionId = 'MANOIR'.$reservation->id.strtoupper(Str::random(10));
            $payment = Payment::create([
                'reservation_id' => $reservation->id,
                'payment_method' => 'widget',
                'provider' => 'feexpay',
                'channel' => 'mtn',
                'transaction_id' => $transactionId,
                'idempotency_key' => (string) Str::uuid(),
                'provider_reference' => 'SEED-'.$transactionId,
                'payment_type' => Payment::TYPE_STAY,
                'status' => Payment::STATUS_PENDING,
                'amount' => $amount,
                'metadata' => ['initiated_at' => $approvedAt->copy()->addMinutes(5)->toIso8601String(), 'seeded' => true],
            ]);

            $number = 'BS-'.$paidAt->format('Y').'-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT);

            $payment->forceFill([
                'status' => Payment::STATUS_SUCCESS,
                'provider_status' => 'SUCCESSFUL',
                'paid_at' => $paidAt,
                'last_checked_at' => $paidAt,
                'invoice_number' => $number,
            ])->save();

            StayVoucher::create([
                'payment_id' => $payment->id,
                'reservation_id' => $reservation->id,
                'number' => $number,
                'transaction_reference' => $payment->provider_reference,
                'amount' => $amount,
                'issued_at' => $paidAt,
            ]);

            $reservation->update(['stay_invoice_number' => $number]);

            return $reservation;
        });

        // Comme un vrai paiement : le sejour bloque l'appartement dans Google Agenda.
        $published = $calendar->publier($reservation->load(['room', 'user']));

        if (filter_var(env('SEED_WITH_EXTENSION', false), FILTER_VALIDATE_BOOL)) {
            $this->seedApprovedExtension($reservation, $room);
        }

        $this->command?->info(sprintf(
            'Séjour %s (#%d) : %s, appartement %d, du %s au %s, %s FCFA payés%s.',
            $reservation->reference(),
            $reservation->id,
            $client->email,
            $room->apartment_number,
            $checkIn->format('d/m/Y'),
            $checkOut->format('d/m/Y'),
            number_format($amount, 0, ',', ' '),
            $published ? ', publié dans Google Agenda' : ', non publié dans Google Agenda'
        ));
    }

    /**
     * Prolongation de deux nuits deja validee par l'administration : il ne
     * reste au client qu'a la payer (SEED_WITH_EXTENSION=1).
     */
    private function seedApprovedExtension(Reservation $reservation, Room $room): void
    {
        $previousCheckOut = $reservation->check_out->copy();
        $requestedCheckOut = $previousCheckOut->copy()->addDays(2);

        if (! $room->isAvailableForDates($previousCheckOut->toDateString(), $requestedCheckOut->toDateString(), $reservation->id)) {
            throw new RuntimeException('Appartement indisponible sur les nuits de la prolongation.');
        }

        $nights = 2;
        $amount = (int) $room->base_price * $nights;

        $extension = StayExtension::create([
            'reservation_id' => $reservation->id,
            'user_id' => $reservation->user_id,
            'previous_check_out' => $previousCheckOut->toDateString(),
            'requested_check_out' => $requestedCheckOut->toDateString(),
            'nights' => $nights,
            'price_per_night' => (int) $room->base_price,
            'amount' => $amount,
            'status' => StayExtension::STATUS_AWAITING_PAYMENT,
            'approved_at' => now()->subMinutes(10),
            'processed_at' => now()->subMinutes(10),
            // Meme regle que la validation : delai borne par la fin du sejour actuel.
            'payment_deadline' => now()
                ->addHours(max(1, (int) config('booking.hold_hours', 12)))
                ->min($previousCheckOut->copy()->endOfDay()),
        ]);

        ReservationNotificationService::sendOnce(
            $reservation,
            'extension_approved_'.$extension->id,
            "Votre prolongation jusqu’au {$requestedCheckOut->format('d/m/Y')} est validée. Réglez ".number_format($amount, 0, ',', ' ')." FCFA dans votre espace client avant le {$extension->payment_deadline->format('d/m/Y à H:i')}."
        );

        $this->command?->info(sprintf(
            'Prolongation #%d validée : départ repoussé au %s, %s FCFA à payer avant le %s.',
            $extension->id,
            $requestedCheckOut->format('d/m/Y'),
            number_format($amount, 0, ',', ' '),
            $extension->payment_deadline->format('d/m/Y à H:i')
        ));
    }
}
