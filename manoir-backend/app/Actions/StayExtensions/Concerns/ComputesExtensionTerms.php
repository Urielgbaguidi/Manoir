<?php

declare(strict_types=1);

namespace App\Actions\StayExtensions\Concerns;

use App\Exceptions\ApartmentMustBeFree;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\DepartureMustBeLater;
use App\Exceptions\StayMustFitMaxNights;
use App\Models\Reservation;
use App\Models\RoomCategory;
use Carbon\Carbon;

/**
 * Regles communes a la demande et a la modification d'une prolongation.
 */
trait ComputesExtensionTerms
{
    /**
     * Dates et prix d'une prolongation jusqu'a la date donnee.
     *
     * @return array{previous_check_out: string, requested_check_out: string, nights: int, price_per_night: int, amount: int}
     *
     * @throws BusinessRuleBroken
     */
    private function terms(Reservation $reservation, string $requestedCheckOut): array
    {
        $currentCheckOut = $reservation->check_out->copy()->startOfDay();
        $newCheckOut = Carbon::parse($requestedCheckOut)->startOfDay();

        if ($newCheckOut->lessThanOrEqualTo($currentCheckOut)) {
            throw new DepartureMustBeLater('La nouvelle date de départ doit être postérieure à la date de départ actuelle ('.$currentCheckOut->format('d/m/Y').').');
        }

        $nights = (int) $currentCheckOut->diffInDays($newCheckOut);
        $totalNights = (int) $reservation->check_in->copy()->startOfDay()->diffInDays($newCheckOut);

        if ($totalNights > (int) config('booking.max_nights', 90)) {
            throw new StayMustFitMaxNights('La durée totale du séjour ne peut excéder '.config('booking.max_nights', 90).' nuits.');
        }

        if (! $reservation->room->isAvailableForDates(
            $currentCheckOut->toDateString(),
            $newCheckOut->toDateString(),
            $reservation->id
        )) {
            throw new ApartmentMustBeFree('L\'appartement n\'est pas disponible jusqu\'à cette date. Essayez une date de départ plus proche.');
        }

        $category = RoomCategory::where('type', $reservation->category_type ?: $reservation->room->type)->first();
        $pricePerNight = $reservation->room->pricePerNight($category);

        return [
            'previous_check_out' => $currentCheckOut->toDateString(),
            'requested_check_out' => $newCheckOut->toDateString(),
            'nights' => $nights,
            'price_per_night' => $pricePerNight,
            'amount' => $nights * $pricePerNight,
        ];
    }
}
