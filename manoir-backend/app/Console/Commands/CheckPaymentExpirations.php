<?php

namespace App\Console\Commands;

use App\Mail\PaymentReminder;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\StayExtension;
use App\Services\Payments\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class CheckPaymentExpirations extends Command
{
    protected $signature = 'reservations:check-expirations';

    protected $description = 'Vérifie les délais de paiement des réservations approuvées, envoie des relances et expire les réservations dépassées.';

    public function handle(PaymentService $payments)
    {
        $this->info('Début de la vérification des expirations de paiement...');

        $now = now();
        $twoHoursFromNow = now()->addHours(2);

        // 1. Gérer les réservations dont le délai est dépassé. Le prestataire est
        // d'abord interrogé sur les paiements en cours : tant qu'il n'a pas
        // répondu, leurs dates restent bloquées (voir AwaitsPayment).
        $payments->settlePendingPayments();

        $processingCutoff = now()->subMinutes(Reservation::confirmationMinutes());
        $expiredReservations = Reservation::paymentOverdue($processingCutoff)
            ->with(['user', 'room'])
            ->get();

        // Prolongations validees mais non payees dans le delai : les nuits
        // retenues sont liberees.
        $expiredExtensions = StayExtension::paymentOverdue($processingCutoff)
            ->get()
            ->filter(fn (StayExtension $extension) => rescue(fn () => $extension->markExpired(), false))
            ->count();
        if ($expiredExtensions > 0) {
            $this->warn("{$expiredExtensions} prolongation(s) expirée(s).");
        }

        foreach ($expiredReservations as $reservation) {
            // Un dossier en erreur n'arrete pas les autres : il est repris a la minute suivante.
            if (! rescue(fn () => $reservation->markExpired(), false)) {
                continue;
            }

            // Enregistrer une notification d'expiration
            Notification::create([
                'user_id' => $reservation->user_id,
                'reservation_id' => $reservation->id,
                'type' => 'reservation_expired',
                'channel' => 'system',
                'status' => 'sent',
                'content' => "La réservation #{$reservation->id} a expiré car le séjour n’a pas été payé dans le délai prévu. L’appartement a été remis à disposition.",
                'metadata' => ['action_url' => '/reservations'],
                'sent_at' => now(),
            ]);

            Log::info("Réservation #{$reservation->id} expirée (délai dépassé).");
            $this->warn("Réservation #{$reservation->id} marquée comme expirée.");
        }

        // 2. Gérer les relances de paiement (délai expire dans <= 2 heures)
        $reminderReservations = Reservation::whereIn('status', [Reservation::STATUS_AWAITING_PAYMENT, Reservation::STATUS_PAYMENT_PROCESSING])
            ->where('payment_deadline', '>', $now)
            ->where('payment_deadline', '<=', $twoHoursFromNow)
            ->whereDate('check_in', '>=', $now->toDateString())
            ->with(['user', 'room'])
            ->get()
            // Un paiement vient de partir : la relance attend sa reponse.
            ->reject(fn (Reservation $reservation) => $reservation->isPaymentBeingConfirmed());

        foreach ($reminderReservations as $reservation) {
            // Vérifier si un rappel a déjà été envoyé
            $alreadySent = Notification::where('reservation_id', $reservation->id)
                ->where('type', 'payment_reminder')
                ->exists();

            if (! $alreadySent) {
                try {
                    Mail::to($reservation->user->email)->send(new PaymentReminder($reservation));

                    Notification::create([
                        'user_id' => $reservation->user_id,
                        'reservation_id' => $reservation->id,
                        'type' => 'payment_reminder',
                        'channel' => 'email',
                        'status' => 'sent',
                        'content' => 'Il reste moins de 2 heures pour régler votre séjour de '.number_format($reservation->amountDue(), 0, ',', ' ')." FCFA (réservation {$reservation->reference()}). Sans paiement, l’appartement sera remis à la location.",
                        'metadata' => ['action_url' => '/reservations'],
                        'sent_at' => now(),
                    ]);

                    Log::info("Rappel de paiement envoyé pour la réservation #{$reservation->id}.");
                    $this->info("Rappel envoyé pour la réservation #{$reservation->id}.");
                } catch (\Exception $e) {
                    Log::error("Erreur lors de l'envoi du rappel pour la réservation #{$reservation->id} : ".$e->getMessage());
                }
            }
        }

        $tomorrow = now()->addDay()->format('Y-m-d');
        $stayReminderReservations = Reservation::where('status', 'CONFIRMEE')
            ->whereDate('check_out', $tomorrow)
            ->with(['user', 'room'])
            ->get();

        foreach ($stayReminderReservations as $reservation) {
            $alreadySent = Notification::where('reservation_id', $reservation->id)
                ->where('type', 'stay_payment_reminder')
                ->exists();

            if (! $alreadySent) {
                Notification::create([
                    'user_id' => $reservation->user_id,
                    'reservation_id' => $reservation->id,
                    'type' => 'stay_payment_reminder',
                    'channel' => 'system',
                    'status' => 'sent',
                    'content' => 'Votre séjour au Manoir se termine demain. Vous pouvez régler vos frais de séjour directement sur votre espace client.',
                    'metadata' => ['action_url' => '/reservations'],
                    'sent_at' => now(),
                ]);
            }
        }

        $startedReservations = Reservation::where('status', 'CONFIRMEE')
            ->whereDate('check_in', $now->toDateString())
            ->get();

        foreach ($startedReservations as $reservation) {
            Notification::firstOrCreate(
                [
                    'user_id' => $reservation->user_id,
                    'reservation_id' => $reservation->id,
                    'type' => 'stay_started',
                ],
                [
                    'channel' => 'system',
                    'status' => 'sent',
                    'content' => "Votre séjour au Manoir commence aujourd’hui pour la réservation #{$reservation->id}. Nous vous souhaitons la bienvenue.",
                    'metadata' => ['action_url' => '/reservations'],
                    'sent_at' => now(),
                ]
            );
        }

        $this->info('Vérification terminée.');
    }
}
