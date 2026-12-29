<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Exceptions\ApartmentMustBeFree;
use App\Exceptions\ArrivalMustNotBePast;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\CategoryMustBeOpen;
use App\Exceptions\CategoryMustExist;
use App\Exceptions\DemandMustBeOpen;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomCategory;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Validation d'une demande par l'administration : un appartement libre est
 * retenu et le paiement s'ouvre pour le client.
 */
final readonly class ApproveReservation
{
    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(Reservation $reservation, ?string $adminNotes = null): Reservation
    {
        Reservation::refreshTimeBasedStatuses();

        if ($reservation->status !== 'EN_ATTENTE') {
            throw new DemandMustBeOpen('Cette demande ne peut plus être confirmée.');
        }

        $category = RoomCategory::where('type', $reservation->category_type ?: $reservation->room->type)->first();

        if (! $category) {
            throw new CategoryMustExist;
        }

        if ($category->is_blocked) {
            throw new CategoryMustBeOpen;
        }

        // Verrou + verification + mise a jour dans UNE seule transaction : deux
        // validations concurrentes sont serialisees (anti double-booking).
        $locked = DB::transaction(function () use ($reservation, $adminNotes, $category): Reservation {
            // Toute la categorie est verrouillee : deux demandes pourraient se
            // rabattre en meme temps sur le meme appartement libre. Les verrous
            // passent avant toute autre lecture, sinon MySQL repondrait avec
            // l'etat de la base d'avant l'attente.
            Room::where('type', $category->type)
                ->orWhere('id', $reservation->room_id)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            // Le client a pu annuler ou changer ses dates entre-temps.
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'EN_ATTENTE') {
                throw new DemandMustBeOpen('Cette demande ne peut plus être confirmée.');
            }

            // L'arrivee du jour meme est acceptee : c'est le cas courant d'un
            // appartement qui se libere le matin et se reloue le soir. Seule une
            // date deja passee condamne la demande.
            if ($locked->check_in->copy()->startOfDay()->lessThan(now()->startOfDay())) {
                $locked->update(['status' => 'EXPIREE']);

                return $locked;
            }

            $locked->update([
                'room_id' => $this->freeRoom($locked, $category)->id,
                'status' => 'VALIDEE_PAIEMENT_REQUIS',
                'admin_notes' => $adminNotes,
                'approved_at' => now(),
                // Meme delai que celui accorde a la reservation directe,
                // sans jamais deborder du jour d'arrivee : au-dela la
                // demande expirerait avant l'echeance et le client paierait
                // dans le vide.
                'payment_deadline' => now()
                    ->addHours(max(1, (int) config('booking.hold_hours', 12)))
                    ->min($locked->check_in->copy()->endOfDay()),
            ]);

            return $locked;
        }, attempts: 3);

        // Refus leve apres la transaction : dedans, il annulerait l'expiration.
        if ($locked->status === 'EXPIREE') {
            throw new ArrivalMustNotBePast('La date d\'arrivée est déjà passée. Cette demande a expiré et ne peut plus être confirmée.');
        }

        $approved = $locked->fresh(['room', 'user', 'payments']);
        $amount = number_format($approved->amountDue(), 0, ',', ' ');

        ReservationNotificationService::sendOnce(
            $approved,
            'reservation_approved',
            "Votre demande #{$approved->id} a été validée. Réglez votre séjour ({$amount} FCFA) dans votre espace client avant le {$approved->payment_deadline->format('d/m/Y à H:i')}."
        );

        $this->mailer->reservationApproved($approved);

        return $approved;
    }

    /**
     * L'appartement demande, sinon un autre de la categorie. En VIP chaque
     * appartement est unique : rien ne le remplace.
     */
    private function freeRoom(Reservation $locked, RoomCategory $category): Room
    {
        $checkIn = $locked->check_in->toDateString();
        $checkOut = $locked->check_out->toDateString();

        if ($locked->room->isAvailableForDates($checkIn, $checkOut, $locked->id)) {
            return $locked->room;
        }

        if ($category->type === 'vip') {
            throw new ApartmentMustBeFree('Cet appartement VIP est déjà bloqué pour ces dates.');
        }

        return $category->availableRoomForDates($checkIn, $checkOut, null, $locked->id)
            ?? throw new ApartmentMustBeFree;
    }
}
