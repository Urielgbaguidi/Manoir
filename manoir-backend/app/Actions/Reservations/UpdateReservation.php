<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Exceptions\ApartmentMustBeFree;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\DemandMustBeOpen;
use App\Exceptions\StayMustFitMaxNights;
use App\Models\Reservation;
use App\Models\RoomCategory;
use App\Services\Notifications\RequestMailer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Modification d'une demande encore EN_ATTENTE (pas encore traitee par
 * l'administration) : nouvelles dates, voyageurs, demandes speciales. Le prix
 * est recalcule et l'administration est prevenue.
 */
final readonly class UpdateReservation
{
    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(Reservation $reservation, string $checkIn, string $checkOut, int $guests, ?string $specialRequests = null): Reservation
    {
        if ($reservation->status !== 'EN_ATTENTE') {
            throw new DemandMustBeOpen('Seule une demande encore en attente de validation peut être modifiée.');
        }

        $room = $reservation->room;

        if (! $room) {
            throw new DemandMustBeOpen('Cette demande ne peut pas être modifiée.');
        }

        $nights = max(1, (int) Carbon::parse($checkIn)->startOfDay()->diffInDays(Carbon::parse($checkOut)->startOfDay()));

        if ($nights > (int) config('booking.max_nights', 90)) {
            throw new StayMustFitMaxNights('La durée du séjour ne peut excéder '.config('booking.max_nights', 90).' nuits.');
        }

        if (! $room->isAvailableForDates($checkIn, $checkOut, $reservation->id)) {
            throw new ApartmentMustBeFree('L\'appartement n\'est pas disponible sur ces nouvelles dates. Essayez d\'autres dates.');
        }

        $category = RoomCategory::where('type', $reservation->category_type ?: $room->type)->first();
        $stayAmount = $nights * $room->pricePerNight($category);

        $updated = DB::transaction(function () use ($reservation, $checkIn, $checkOut, $guests, $specialRequests, $stayAmount): Reservation {
            // Statut relu sous verrou : l'administration a pu traiter la demande
            // entre-temps, et une demande validee ne doit plus changer de dates.
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'EN_ATTENTE') {
                throw new DemandMustBeOpen('Votre demande vient d\'être traitée par l\'équipe du Manoir : elle ne peut plus être modifiée.');
            }

            $locked->update([
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'guests' => $guests,
                'special_requests' => $specialRequests,
                'total_price' => $stayAmount,
                'stay_amount' => $stayAmount,
            ]);

            return $locked;
        }, attempts: 3);

        if ($updated->wasChanged(['check_in', 'check_out', 'guests', 'special_requests'])) {
            $this->mailer->reservationRequestUpdated($updated->fresh(['user', 'room']));
        }

        return $updated;
    }
}
