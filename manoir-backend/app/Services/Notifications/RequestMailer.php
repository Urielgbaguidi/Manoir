<?php

namespace App\Services\Notifications;

use App\Mail\ManoirNotificationMail;
use App\Models\AdminInvitation;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\StayExtension;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Mails lies aux demandes : notification a l'admin a chaque nouvelle demande,
 * confirmation au client apres validation, confirmation de paiement.
 *
 * Redaction : phrases courtes, sans tiret ni separateur decoratif dans les
 * objets et les textes ; le montant est mis en avant quand il compte.
 *
 * Les mails partent juste APRES l'envoi de la reponse HTTP (`defer`) : le
 * client n'attend jamais le serveur SMTP, et aucun worker de file d'attente
 * n'est necessaire. Un echec d'envoi ne bloque jamais la requete : il est
 * journalise.
 */
class RequestMailer
{
    /** Validite du lien de telechargement de la facture envoye par mail. */
    private const DOWNLOAD_LINK_DAYS = 30;

    public function newReservationRequest(Reservation $reservation): void
    {
        $reservation->loadMissing(['user', 'room']);

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Nouvelle demande de réservation {$reservation->reference()}",
            title: 'Nouvelle demande de réservation',
            paragraphs: ['Une demande de réservation attend votre validation.'],
            details: [
                'Type de demande' => 'Réservation',
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Séjour' => $this->stayPeriod($reservation),
                'Voyageurs' => (string) $reservation->guests,
            ],
            highlight: ['label' => 'Montant du séjour', 'value' => $this->money((int) $reservation->stay_amount)],
            actionUrl: $this->adminUrl('reservation', $reservation->id),
            actionLabel: 'Voir la demande',
        ));
    }

    public function newExtensionRequest(StayExtension $extension): void
    {
        $extension->loadMissing(['reservation.user', 'reservation.room']);
        $reservation = $extension->reservation;

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Demande de prolongation pour le séjour {$reservation->reference()}",
            title: 'Nouvelle demande de prolongation',
            paragraphs: ['Un client en séjour souhaite prolonger. La demande attend votre validation.'],
            details: [
                'Type de demande' => 'Prolongation de séjour',
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Départ actuel' => $extension->previous_check_out->format('d/m/Y'),
                'Départ demandé' => $extension->requested_check_out->format('d/m/Y'),
                'Nuits supplémentaires' => (string) $extension->nights,
            ],
            highlight: ['label' => 'Montant de la prolongation', 'value' => $this->money((int) $extension->amount)],
            actionUrl: $this->adminUrl('extension', $extension->id),
            actionLabel: 'Voir la demande',
        ));
    }

    public function reservationApproved(Reservation $reservation): void
    {
        $reservation->loadMissing(['user', 'room']);

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: "Votre réservation {$reservation->reference()} est validée",
            title: 'Votre réservation est validée',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: array_values(array_filter([
                'Votre demande de réservation '.$this->stayPeriod($reservation).' ('.$this->apartmentLabel($reservation, withName: false).') a été validée. Vous pouvez régler votre séjour dès maintenant depuis votre espace client.',
                $reservation->admin_notes ? 'Message de l\'équipe : '.$reservation->admin_notes : null,
            ])),
            highlight: [
                'label' => 'Montant à régler',
                'value' => $this->money($reservation->amountDue()),
                'note' => $reservation->payment_deadline
                    ? 'À régler avant le '.$this->dateTime($reservation->payment_deadline).'. Passé ce délai, l\'appartement sera remis à la location.'
                    : null,
            ],
            preheader: 'Montant à régler : '.$this->money($reservation->amountDue()),
            actionUrl: $this->frontendUrl('/espace-client/reservations?reservation='.$reservation->id),
            actionLabel: 'Payer mon séjour',
        ));
    }

    /**
     * Annulation par le client : confirmation au client, alerte a
     * l'administration (appartement libere, remboursement eventuel).
     */
    public function reservationCancelled(Reservation $reservation): void
    {
        $reservation->loadMissing(['user', 'room']);
        $refund = (int) ($reservation->cancellation_refund_amount ?? 0);
        $refundHighlight = $refund > 0
            ? ['label' => 'Montant à rembourser', 'value' => $this->money($refund)]
            : null;

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Réservation {$reservation->reference()} annulée par le client",
            title: 'Une réservation a été annulée',
            paragraphs: array_values(array_filter([
                'Le client a annulé sa réservation. L\'appartement est de nouveau disponible sur ces dates.',
                $refund > 0 ? 'Un remboursement est à effectuer.' : null,
            ])),
            details: [
                'Réservation' => $reservation->reference(),
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Séjour' => $this->stayPeriod($reservation),
            ],
            highlight: $refundHighlight,
            actionUrl: $this->adminUrl('reservation', $reservation->id),
            actionLabel: 'Voir la réservation',
        ));

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: "Votre réservation {$reservation->reference()} est annulée",
            title: 'Votre réservation est annulée',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: [
                'Nous confirmons l\'annulation de votre réservation '.$reservation->reference().' '.$this->stayPeriod($reservation).'.',
                $refund > 0
                    ? 'Le remboursement sera effectué sous 48 à 72 heures.'
                    : 'Aucun paiement n\'avait été effectué, l\'annulation est donc sans frais.',
            ],
            highlight: $refundHighlight,
            actionUrl: $this->frontendUrl('/rooms'),
            actionLabel: 'Réserver à nouveau',
        ));
    }

    /**
     * Invitation a rejoindre l'equipe d'administration : lien pour choisir
     * son mot de passe (valable 24 heures).
     */
    public function adminInvitation(AdminInvitation $invitation, string $token, User $inviter): void
    {
        $this->deliver([$invitation->email], new ManoirNotificationMail(
            mailSubject: 'Invitation à administrer Le Manoir',
            title: 'Invitation à l\'administration du Manoir',
            greeting: 'Bonjour '.$invitation->first_name.',',
            paragraphs: [
                $inviter->name.' vous invite à rejoindre l\'équipe d\'administration du Manoir.',
                'Pour activer votre accès, choisissez votre mot de passe avec le bouton ci-dessous. Ce lien est valable '.AdminInvitation::DUREE_HEURES.' heures et ne fonctionne qu\'une fois.',
                'Si vous ne vous attendiez pas à cette invitation, vous pouvez ignorer ce message.',
            ],
            actionUrl: $this->frontendUrl('/auth/invitation?'.http_build_query([
                'email' => $invitation->email,
                'token' => $token,
            ])),
            actionLabel: 'Choisir mon mot de passe',
        ));
    }

    /**
     * Compte existant promu administrateur.
     */
    public function adminPromoted(User $user): void
    {
        $this->toClient($user, new ManoirNotificationMail(
            mailSubject: 'Vous êtes administrateur du Manoir',
            title: 'Accès administrateur activé',
            greeting: 'Bonjour '.$user->name.',',
            paragraphs: [
                'Votre compte dispose désormais des droits d\'administration du Manoir. Connectez-vous avec vos identifiants habituels pour y accéder.',
            ],
            actionUrl: $this->frontendUrl('/auth/login'),
            actionLabel: 'Me connecter',
        ));
    }

    public function reservationRejected(Reservation $reservation): void
    {
        $reservation->loadMissing(['user', 'room']);

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: "Votre demande de réservation {$reservation->reference()}",
            title: 'Votre demande n\'a pas pu être acceptée',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: array_values(array_filter([
                'Nous sommes désolés, votre demande de réservation '.$this->stayPeriod($reservation).' n\'a pas pu être acceptée. Aucun paiement ne vous sera demandé.',
                $reservation->admin_notes ? 'Motif : '.$reservation->admin_notes : null,
                'D\'autres dates sont peut-être disponibles sur notre site.',
            ])),
            actionUrl: $this->frontendUrl('/rooms'),
            actionLabel: 'Voir les disponibilités',
        ));
    }

    public function extensionApproved(StayExtension $extension): void
    {
        $extension->loadMissing(['reservation.user', 'reservation.room']);
        $reservation = $extension->reservation;

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: 'Votre prolongation est validée',
            title: 'Votre prolongation est validée',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: array_values(array_filter([
                'Votre demande de prolongation jusqu\'au '.$extension->requested_check_out->format('d/m/Y').' a été validée ('.$this->nights((int) $extension->nights).'). Réglez-la depuis votre espace client pour la confirmer.',
                $extension->admin_notes ? 'Message de l\'équipe : '.$extension->admin_notes : null,
            ])),
            highlight: [
                'label' => 'Montant à régler',
                'value' => $this->money((int) $extension->amount),
                'note' => $extension->payment_deadline
                    ? 'À régler avant le '.$this->dateTime($extension->payment_deadline).'.'
                    : null,
            ],
            preheader: 'Montant à régler : '.$this->money((int) $extension->amount),
            actionUrl: $this->frontendUrl('/espace-client/reservations?reservation='.$reservation->id),
            actionLabel: 'Payer ma prolongation',
        ));
    }

    public function extensionRejected(StayExtension $extension): void
    {
        $extension->loadMissing(['reservation.user']);
        $reservation = $extension->reservation;

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: 'Votre demande de prolongation',
            title: 'Votre prolongation n\'a pas pu être acceptée',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: array_values(array_filter([
                'Nous sommes désolés, votre demande de prolongation n\'a pas pu être acceptée. Votre départ reste prévu le '.$extension->previous_check_out->format('d/m/Y').'.',
                $extension->admin_notes ? 'Motif : '.$extension->admin_notes : null,
            ])),
        ));
    }

    /**
     * Confirmation de paiement : courte, avec un bouton qui telecharge la
     * facture directement (lien signe, sans connexion). Aucune piece jointe.
     */
    public function paymentConfirmed(Payment $payment): void
    {
        $payment->loadMissing(['reservation.user', 'reservation.room', 'voucher']);
        $reservation = $payment->reservation;
        $voucher = $payment->voucher;

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: "Paiement reçu pour votre réservation {$reservation->reference()}",
            title: 'Paiement confirmé',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: [
                'Nous avons bien reçu votre paiement pour votre séjour '.$this->stayPeriod($reservation).'. Merci de votre confiance. Votre facture est disponible ci-dessous, présentez-la à votre arrivée.',
            ],
            highlight: ['label' => 'Montant payé', 'value' => $this->money((int) $payment->amount)],
            preheader: 'Votre facture est prête à être téléchargée.',
            actionUrl: $voucher
                ? URL::temporarySignedRoute('vouchers.signed-download', now()->addDays(self::DOWNLOAD_LINK_DAYS), ['voucherId' => $voucher->id])
                : $this->frontendUrl('/espace-client/reservations?reservation='.$reservation->id),
            actionLabel: $voucher ? 'Télécharger ma facture' : 'Voir ma réservation',
        ));
    }

    private function toClient(?User $user, ManoirNotificationMail $mail): void
    {
        if (! $user?->email) {
            return;
        }

        $this->deliver([$user->email], $mail);
    }

    private function toAdmins(ManoirNotificationMail $mail): void
    {
        $recipients = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('mail.admin_notification_address', ''))
        )));

        if ($recipients === []) {
            $recipients = User::query()
                ->where(fn ($query) => $query->where('is_admin', true)->orWhere('is_super_admin', true))
                ->pluck('email')
                ->all();
        }

        if ($recipients === []) {
            Log::warning('Aucun destinataire admin pour : '.$mail->mailSubject);

            return;
        }

        $this->deliver($recipients, $mail);
    }

    /**
     * @param  array<int, string>  $recipients
     */
    private function deliver(array $recipients, ManoirNotificationMail $mail): void
    {
        defer(function () use ($recipients, $mail): void {
            try {
                Mail::to($recipients)->send($mail);
            } catch (Throwable $exception) {
                Log::error('Envoi de mail impossible : '.$exception->getMessage(), ['subject' => $mail->mailSubject]);
            }
        });
    }

    private function adminUrl(string $type, int $id): string
    {
        return $this->frontendUrl('/admin/reservations?type='.$type.'&id='.$id);
    }

    private function frontendUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }

    private function clientLabel(?User $user): string
    {
        return $user ? $user->name.' ('.$user->email.')' : 'Inconnu';
    }

    private function phone(?User $user): string
    {
        return (string) ($user?->phone ?: 'Non renseigné');
    }

    private function apartmentLabel(Reservation $reservation, bool $withName = true): string
    {
        $room = $reservation->room;

        if (! $room) {
            return 'Appartement';
        }

        if (! $room->apartment_number) {
            return (string) $room->name;
        }

        $label = 'Appartement N°'.$room->apartment_number;

        return $withName && $room->name ? $label.' ('.$room->name.')' : $label;
    }

    private function stayPeriod(Reservation $reservation): string
    {
        return 'du '.$reservation->check_in->format('d/m/Y').' au '.$reservation->check_out->format('d/m/Y');
    }

    private function nights(int $nights): string
    {
        return $nights.' '.($nights > 1 ? 'nuits supplémentaires' : 'nuit supplémentaire');
    }

    private function dateTime(\DateTimeInterface $date): string
    {
        return $date->format('d/m/Y à H:i');
    }

    private function money(int $amount): string
    {
        return number_format($amount, 0, ',', ' ').' FCFA';
    }
}
