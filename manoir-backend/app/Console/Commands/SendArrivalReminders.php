<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Services\WhatsAppMessenger;
use App\Mail\ArrivalReminder;
use App\Models\Reservation;
use App\Services\ReservationNotificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

#[Signature('reservations:remind-arrivals')]
#[Description('Rappelle leur arrivee, une seule fois, aux clients qui ont reserve a l\'avance (mail, et WhatsApp si configure).')]
class SendArrivalReminders extends Command
{
    /** Le rappel part 2 jours avant l'arrivee (la veille si le serveur etait arrete). */
    public const DAYS_BEFORE = 2;

    /** Reserve moins de 4 jours a l'avance, le client n'a pas eu le temps d'oublier. */
    public const MIN_DAYS_AHEAD = 4;

    private const TYPE = 'arrival_reminder';

    public function handle(WhatsAppMessenger $whatsApp): int
    {
        $reservations = Reservation::query()
            ->where('status', 'SEJOUR_PAYE')
            ->whereDate('check_in', '>', now()->toDateString())
            ->whereDate('check_in', '<=', now()->addDays(self::DAYS_BEFORE)->toDateString())
            ->whereDoesntHave('notifications', fn ($query) => $query->where('type', self::TYPE))
            ->with(['user', 'room'])
            ->get()
            ->filter(fn (Reservation $reservation) => $this->wasBookedAhead($reservation));

        $sent = 0;

        foreach ($reservations as $reservation) {
            try {
                Mail::to($reservation->user->email)->send(new ArrivalReminder($reservation));
            } catch (Throwable $exception) {
                // Non note : repris au passage suivant, sans arreter les autres.
                Log::error("Rappel d'arrivee impossible pour la reservation #{$reservation->id} : ".$exception->getMessage());

                continue;
            }

            ReservationNotificationService::sendOnce(
                $reservation,
                self::TYPE,
                "Votre séjour {$reservation->reference()} commence le {$reservation->check_in->format('d/m/Y')}, à partir de ".config('booking.check_in_time').'.',
            );

            $whatsApp->sendTemplate(
                (string) $reservation->user->phone,
                (string) config('services.whatsapp.arrival_template'),
                [
                    $reservation->user->name,
                    $reservation->check_in->format('d/m/Y'),
                    (string) config('booking.check_in_time'),
                    (string) ($reservation->room?->name ?? 'Appartement'),
                ],
            );

            $sent++;
        }

        $this->info("{$sent} rappel(s) d'arrivee envoye(s).");

        return self::SUCCESS;
    }

    /** Reserve assez tot, et pas paye aujourd'hui : la confirmation vient alors de partir. */
    private function wasBookedAhead(Reservation $reservation): bool
    {
        return $reservation->created_at->startOfDay()->addDays(self::MIN_DAYS_AHEAD)->lessThanOrEqualTo($reservation->check_in)
            && ! $reservation->stay_paid_at?->isToday();
    }
}
