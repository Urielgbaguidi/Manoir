<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Exceptions\ApartmentMustBeFree;
use App\Exceptions\ApartmentMustNotBeRequestedTwice;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\CategoryMustBeOpen;
use App\Exceptions\StayMustFitMaxNights;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomCategory;
use App\Models\User;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Demande de reservation : gratuite, sans paiement. Elle passe EN_ATTENTE et
 * l'administration est prevenue par mail ; le paiement ne s'ouvre qu'apres
 * validation.
 */
final readonly class CreateReservation
{
    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(
        User $client,
        RoomCategory $category,
        string $checkIn,
        string $checkOut,
        int $guests,
        ?int $preferredRoomId = null,
        ?string $specialRequests = null,
    ): Reservation {
        Reservation::refreshTimeBasedStatuses();

        if ($category->is_blocked) {
            throw new CategoryMustBeOpen;
        }

        // Une demande ou un sejour deja en cours sur cet appartement : le
        // client gere celui-ci plutot que d'en cumuler un second. Verifie avant
        // la disponibilite, sinon son propre sejour paye lui serait annonce
        // comme « appartement indisponible ».
        if ($preferredRoomId) {
            $this->refuseDuplicate($client, $preferredRoomId);
        }

        $room = $category->availableRoomForDates($checkIn, $checkOut, $preferredRoomId)
            ?? throw $this->unavailable($category, $checkIn, $checkOut, $preferredRoomId);

        $nights = max(1, (int) Carbon::parse($checkIn)->startOfDay()->diffInDays(Carbon::parse($checkOut)->startOfDay()));

        // Garde-fou: duree de sejour raisonnable.
        if ($nights > (int) config('booking.max_nights', 90)) {
            throw new StayMustFitMaxNights('La durée du séjour ne peut excéder '.config('booking.max_nights', 90).' nuits.');
        }

        $stayAmount = $nights * $room->pricePerNight($category);

        // Paiement integral apres validation : pas d'acompte. La demande ne
        // retient pas l'appartement ; la disponibilite est reverifiee au
        // moment de la validation par l'administration.
        $reservation = DB::transaction(function () use ($client, $room, $category, $checkIn, $checkOut, $guests, $stayAmount, $specialRequests): Reservation {
            // Un client a la fois : deux envois au meme moment creeraient deux
            // demandes sur le meme appartement.
            User::whereKey($client->id)->lockForUpdate()->first();

            $this->refuseDuplicate($client, $room->id);

            return Reservation::create([
                'user_id' => $client->id,
                'room_id' => $room->id,
                'category_type' => $category->type,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'guests' => $guests,
                'total_price' => $stayAmount,
                'deposit_daily_rate' => 0,
                'deposit_amount' => 0,
                'stay_amount' => $stayAmount,
                'status' => 'EN_ATTENTE',
                'special_requests' => $specialRequests,
            ]);
        }, attempts: 3);

        ReservationNotificationService::sendOnce(
            $reservation,
            'reservation_submitted',
            "Votre demande de réservation #{$reservation->id} a bien été envoyée. L’équipe du Manoir va l’examiner : vous recevrez un email dès sa validation, et le paiement s’ouvrira dans votre espace client."
        );

        $this->mailer->newReservationRequest($reservation);

        return $reservation;
    }

    /**
     * Refus quand le client a deja une reservation vivante sur cet
     * appartement ; l'exception la porte et permet au site de l'y renvoyer.
     */
    private function refuseDuplicate(User $client, int $roomId): void
    {
        if ($existing = Reservation::activeForUserAndRoom($client->id, $roomId)) {
            throw new ApartmentMustNotBeRequestedTwice($existing);
        }
    }

    private function unavailable(RoomCategory $category, string $checkIn, string $checkOut, ?int $preferredRoomId): ApartmentMustBeFree
    {
        if (! $preferredRoomId) {
            return new ApartmentMustBeFree('Aucun appartement disponible pour ces dates. Veuillez choisir d\'autres dates.');
        }

        // Le client choisit un appartement precis : lui repondre « aucun
        // appartement disponible » serait faux si un autre de la meme categorie
        // est libre.
        $libres = $category->rooms()
            ->bookable()
            ->get()
            ->filter(fn (Room $autre) => $autre->isAvailableForDates($checkIn, $checkOut))
            ->pluck('apartment_number')
            ->values();

        return new ApartmentMustBeFree(
            $libres->isEmpty()
                ? 'Cet appartement n\'est pas disponible sur ces dates, et aucun autre de cette catégorie ne l\'est non plus.'
                : 'Cet appartement n\'est pas disponible sur ces dates. Appartement(s) libre(s) : N°'.$libres->join(', N°'),
            alternatives: $libres->all(),
        );
    }
}
