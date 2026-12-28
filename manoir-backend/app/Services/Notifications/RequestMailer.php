<?php

namespace App\Services\Notifications;

use App\Mail\ManoirNotificationMail;
use App\Models\AdminInvitation;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\StayExtension;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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

    /** Plus long que la vie d'une demande en attente. */
    private const UPDATE_MAIL_MEMORY_DAYS = 365;

    public function newReservationRequest(Reservation $reservation): void
    {
        $reservation->loadMissing(['user', 'room']);

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Nouvelle demande de réservation {$reservation->reference()}, séjour {$this->shortPeriod($reservation)}",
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

    /**
     * Le client a modifie sa demande encore en attente : l'administration
     * voit les nouvelles dates avant de la valider. Un seul mail par demande.
     */
    public function reservationRequestUpdated(Reservation $reservation): void
    {
        if (! $this->isFirstUpdate("reservation:{$reservation->id}")) {
            return;
        }

        $reservation->loadMissing(['user', 'room']);

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Demande de réservation {$reservation->reference()} modifiée, séjour {$this->shortPeriod($reservation)}",
            title: 'Demande de réservation modifiée',
            paragraphs: ['Le client a modifié sa demande, toujours en attente de votre validation. Voici les nouvelles informations. S\'il la modifie encore, vous ne recevrez pas d\'autre mail : la demande à jour est dans l\'administration.'],
            details: [
                'Type de demande' => 'Réservation modifiée',
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Séjour' => $this->stayPeriod($reservation),
                'Voyageurs' => (string) $reservation->guests,
            ],
            highlight: ['label' => 'Nouveau montant du séjour', 'value' => $this->money((int) $reservation->stay_amount)],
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
            details: ['Type de demande' => 'Prolongation de séjour', ...$this->extensionDetails($extension)],
            highlight: ['label' => 'Montant de la prolongation', 'value' => $this->money((int) $extension->amount)],
            actionUrl: $this->adminUrl('extension', $extension->id),
            actionLabel: 'Voir la demande',
        ));
    }

    /**
     * Le client a change la date demandee avant validation : l'administration
     * voit la nouvelle date avant de la valider. Un seul mail par demande.
     */
    public function extensionRequestUpdated(StayExtension $extension): void
    {
        if (! $this->isFirstUpdate("extension:{$extension->id}")) {
            return;
        }

        $extension->loadMissing(['reservation.user', 'reservation.room']);

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Demande de prolongation modifiée pour le séjour {$extension->reservation->reference()}",
            title: 'Demande de prolongation modifiée',
            paragraphs: ['Le client a changé la date demandée. La demande attend toujours votre validation. S\'il la modifie encore, vous ne recevrez pas d\'autre mail : la demande à jour est dans l\'administration.'],
            details: ['Type de demande' => 'Prolongation modifiée', ...$this->extensionDetails($extension)],
            highlight: ['label' => 'Nouveau montant de la prolongation', 'value' => $this->money((int) $extension->amount)],
            actionUrl: $this->adminUrl('extension', $extension->id),
            actionLabel: 'Voir la demande',
        ));
    }

    /**
     * Un client qui modifie sa demande en boucle ne doit pas epuiser le quota
     * d'envoi : seule la premiere modification part par mail. Les suivantes se
     * voient dans l'administration.
     */
    private function isFirstUpdate(string $demand): bool
    {
        return Cache::add("mail-modification:{$demand}", true, now()->addDays(self::UPDATE_MAIL_MEMORY_DAYS));
    }

    /**
     * @return array<string, string>
     */
    private function extensionDetails(StayExtension $extension): array
    {
        $reservation = $extension->reservation;

        return [
            'Client' => $this->clientLabel($reservation->user),
            'Téléphone' => $this->phone($reservation->user),
            'Appartement' => $this->apartmentLabel($reservation),
            'Départ actuel' => $extension->previous_check_out->format('d/m/Y'),
            'Départ demandé' => $extension->requested_check_out->format('d/m/Y'),
            'Nuits supplémentaires' => (string) $extension->nights,
        ];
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
                $reservation->admin_notes ? ['label' => 'Message de l\'équipe', 'text' => $reservation->admin_notes] : null,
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
     * Annulation par le client : alerte a l'administration (appartement
     * libere, remboursement eventuel), confirmation au client si demandee.
     */
    public function reservationCancelled(Reservation $reservation, bool $notifyClient = true): void
    {
        $reservation->loadMissing(['user', 'room']);
        $refund = (int) ($reservation->cancellation_refund_amount ?? 0);
        $wasPaid = $reservation->wasPaid();
        $reason = $reservation->cancellation_reason;
        $duringStay = $reservation->wasCancelledDuringStay();
        $refundHighlight = $refund > 0
            ? ['label' => 'Montant à rembourser', 'value' => $this->money($refund)]
            : null;

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: match (true) {
                $duringStay => "Séjour en cours {$reservation->reference()} annulé par le client, séjour {$this->shortPeriod($reservation)}",
                $wasPaid => "Séjour payé {$reservation->reference()} annulé par le client, séjour {$this->shortPeriod($reservation)}",
                default => "Réservation {$reservation->reference()} annulée par le client, séjour {$this->shortPeriod($reservation)}",
            },
            title: match (true) {
                $duringStay => 'Un séjour en cours a été annulé',
                $wasPaid => 'Un séjour payé a été annulé',
                default => 'Une réservation a été annulée',
            },
            paragraphs: array_values(array_filter([
                match (true) {
                    $duringStay => 'Le client a annulé son séjour alors qu\'il était sur place. L\'appartement est de nouveau disponible dès aujourd\'hui. La suite est à voir directement avec le client.',
                    $wasPaid => 'Le client a annulé un séjour déjà payé. L\'appartement est de nouveau disponible sur ces dates. La suite est à voir directement avec le client.',
                    default => 'Le client a annulé sa réservation. L\'appartement est de nouveau disponible sur ces dates.',
                },
                $reason ? ['label' => 'Motif du client', 'text' => $reason] : null,
            ])),
            details: [
                'Réservation' => $reservation->reference(),
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Séjour' => $this->stayPeriod($reservation),
                ...($duringStay ? ['Annulé le' => $reservation->cancelled_at->format('d/m/Y à H:i')] : []),
            ],
            highlight: $refundHighlight ?? ($wasPaid
                ? ['label' => 'Montant payé par le client', 'value' => $this->money((int) $reservation->stay_amount)]
                : null),
            actionUrl: $this->adminUrl('reservation', $reservation->id),
            actionLabel: 'Voir la réservation',
        ));

        if (! $notifyClient) {
            return;
        }

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: "Votre réservation {$reservation->reference()} est annulée",
            title: 'Votre réservation est annulée',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: array_values(array_filter([
                'Nous confirmons l\'annulation de votre réservation '.$reservation->reference().' '.$this->stayPeriod($reservation).'.',
                $reason ? 'Votre motif : '.$reason : null,
                $wasPaid
                    ? 'Votre motif a été transmis à l\'équipe du Manoir, qui vous contactera pour la suite.'
                    : 'Aucun paiement n\'avait été effectué, l\'annulation est donc sans frais.',
            ])),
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
    public function reservationRejected(Reservation $reservation): void
    {
        $reservation->loadMissing(['user', 'room']);

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: "Votre demande de réservation {$reservation->reference()}",
            title: 'Votre demande n\'a pas pu être acceptée',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: array_values(array_filter([
                'Nous sommes désolés, votre demande de réservation '.$this->stayPeriod($reservation).' n\'a pas pu être acceptée. Aucun paiement ne vous sera demandé.',
                $reservation->admin_notes ? ['label' => 'Motif', 'text' => $reservation->admin_notes] : null,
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
                $extension->admin_notes ? ['label' => 'Message de l\'équipe', 'text' => $extension->admin_notes] : null,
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
                $extension->admin_notes ? ['label' => 'Motif', 'text' => $extension->admin_notes] : null,
            ])),
        ));
    }

    /**
     * Annulation d'une demande de prolongation par le client : alerte a
     * l'administration, confirmation au client.
     */
    public function extensionCancelled(StayExtension $extension): void
    {
        $extension->loadMissing(['reservation.user', 'reservation.room']);
        $reservation = $extension->reservation;

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Prolongation annulée par le client pour le séjour {$reservation->reference()}",
            title: 'Une prolongation a été annulée',
            paragraphs: [
                'Le client a annulé sa demande de prolongation avant paiement. Les nuits demandées sont de nouveau disponibles.',
            ],
            details: [
                'Séjour' => $reservation->reference(),
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Départ maintenu' => $extension->previous_check_out->format('d/m/Y'),
                'Départ qui était demandé' => $extension->requested_check_out->format('d/m/Y'),
            ],
            actionUrl: $this->adminUrl('extension', $extension->id),
            actionLabel: 'Voir la demande',
        ));

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: 'Votre demande de prolongation est annulée',
            title: 'Votre prolongation est annulée',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: [
                'Nous confirmons l\'annulation de votre demande de prolongation jusqu\'au '.$extension->requested_check_out->format('d/m/Y').'. Aucun paiement n\'a été effectué.',
                'Votre départ reste prévu le '.$extension->previous_check_out->format('d/m/Y').'.',
            ],
        ));
    }

    /**
     * Paiement confirme (sejour ou prolongation) :
     * - au client, un mail court avec la facture (lien signe, sans connexion,
     *   aucune piece jointe) et un bouton qui ajoute le sejour a son agenda
     *   Google ;
     * - a l'administration, une alerte avec le montant encaisse.
     */
    public function paymentConfirmed(Payment $payment): void
    {
        $payment->loadMissing(['reservation.user', 'reservation.room', 'voucher', 'stayExtension']);
        $reservation = $payment->reservation;
        $extension = $payment->stayExtension;
        $voucher = $payment->invoiceVoucher();

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: $extension
                ? "Paiement reçu pour la prolongation de votre séjour {$reservation->reference()}"
                : "Paiement reçu pour votre réservation {$reservation->reference()}",
            title: 'Paiement confirmé',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: [
                $extension
                    ? 'Nous avons bien reçu le paiement de votre prolongation. Votre départ est désormais prévu le '.$extension->requested_check_out->format('d/m/Y').'. Votre facture a été mise à jour avec le montant total de votre séjour.'
                    : 'Nous avons bien reçu votre paiement pour votre séjour '.$this->stayPeriod($reservation).'. Merci de votre confiance. Votre facture est disponible ci-dessous, présentez-la à votre arrivée.',
            ],
            highlight: ['label' => 'Montant payé', 'value' => $this->money((int) $payment->amount)],
            preheader: 'Votre facture est prête à être téléchargée.',
            actionUrl: $voucher
                ? URL::temporarySignedRoute('vouchers.signed-download', now()->addDays(self::DOWNLOAD_LINK_DAYS), ['voucherId' => $voucher->id])
                : $this->frontendUrl('/espace-client/reservations?reservation='.$reservation->id),
            actionLabel: $voucher ? 'Télécharger ma facture' : 'Voir ma réservation',
            secondaryActionUrl: $this->googleCalendarUrl($reservation, $extension),
            secondaryActionLabel: 'Ajouter à mon agenda Google',
        ));

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: $extension
                ? "Paiement reçu pour la prolongation du séjour {$reservation->reference()}"
                : "Paiement reçu pour la réservation {$reservation->reference()}, séjour {$this->shortPeriod($reservation)}",
            title: $extension ? 'Prolongation payée' : 'Séjour payé',
            paragraphs: [
                $extension
                    ? 'Le client a réglé sa prolongation. Le départ est reporté au '.$extension->requested_check_out->format('d/m/Y').'.'
                    : 'Le client a réglé son séjour. La réservation est confirmée.',
            ],
            details: array_filter([
                'Réservation' => $reservation->reference(),
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Séjour' => $this->stayPeriod($reservation),
                'Nuits supplémentaires' => $extension ? (string) $extension->nights : null,
                'Référence de paiement' => $payment->provider_reference ? (string) $payment->provider_reference : null,
            ]),
            highlight: ['label' => 'Montant encaissé', 'value' => $this->money((int) $payment->amount)],
            actionUrl: $extension
                ? $this->adminUrl('extension', $extension->id)
                : $this->adminUrl('reservation', $reservation->id),
            actionLabel: 'Voir la demande',
        ));
    }

    /**
     * Argent recu pour une demande qui n'etait plus payable : le client sait que
     * rien n'est confirme, l'administration a de quoi le rembourser.
     */
    public function paymentToRefund(Payment $payment): void
    {
        $payment->loadMissing(['reservation.user', 'reservation.room', 'stayExtension']);
        $reservation = $payment->reservation;
        $extension = $payment->stayExtension;

        $this->toClient($reservation->user, new ManoirNotificationMail(
            mailSubject: "Votre paiement n'est pas confirmé pour la réservation {$reservation->reference()}",
            title: 'Paiement à rembourser',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: [
                'Votre paiement est arrivé alors que '.$payment->refundReason().'. Il ne confirme pas '.($extension ? 'votre prolongation' : 'votre séjour').'.',
                'L\'équipe du Manoir vous contactera pour le remboursement.',
            ],
            highlight: ['label' => 'Montant reçu', 'value' => $this->money((int) $payment->amount)],
            actionUrl: $this->frontendUrl('/espace-client/reservations?reservation='.$reservation->id),
            actionLabel: 'Voir ma réservation',
        ));

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Paiement à rembourser pour la réservation {$reservation->reference()}",
            title: 'Paiement à rembourser',
            paragraphs: [
                'Un paiement est arrivé alors que '.$payment->refundReason().'. Rien n\'a été confirmé. Le remboursement se règle directement avec le client.',
            ],
            details: array_filter([
                'Réservation' => $reservation->reference(),
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Séjour' => $this->stayPeriod($reservation),
                'Référence de paiement' => $payment->provider_reference ? (string) $payment->provider_reference : null,
            ]),
            highlight: ['label' => 'Montant à rembourser', 'value' => $this->money((int) $payment->amount)],
            actionUrl: $this->frontendUrl('/admin/paiements'),
            actionLabel: 'Voir les paiements',
        ));
    }

    /**
     * Argent annonce par le prestataire que le site ne peut pas rattacher seul :
     * a l'administration de verifier.
     */
    public function paymentToReview(Payment $payment, string $transactionReference, string $explanation): void
    {
        $payment->loadMissing(['reservation.user', 'reservation.room']);
        $reservation = $payment->reservation;

        $this->toAdmins(new ManoirNotificationMail(
            mailSubject: "Paiement à vérifier pour la réservation {$reservation->reference()}",
            title: 'Paiement à vérifier',
            paragraphs: [$explanation],
            details: [
                'Réservation' => $reservation->reference(),
                'Client' => $this->clientLabel($reservation->user),
                'Téléphone' => $this->phone($reservation->user),
                'Appartement' => $this->apartmentLabel($reservation),
                'Séjour' => $this->stayPeriod($reservation),
                'Transaction à vérifier' => $transactionReference,
            ],
            highlight: ['label' => 'Montant attendu', 'value' => $this->money((int) $payment->amount)],
            actionUrl: $this->frontendUrl('/admin/paiements'),
            actionLabel: 'Voir les paiements',
        ));
    }

    /**
     * Lien « Ajouter a Google Agenda » : ouvre l'agenda Google du client avec
     * le sejour pre-rempli (aucun acces a son compte n'est necessaire). Pour
     * une prolongation, l'evenement couvre les nuits supplementaires.
     */
    private function googleCalendarUrl(Reservation $reservation, ?StayExtension $extension = null): string
    {
        $timezone = (string) config('app.timezone');
        $arrival = $extension ? $extension->previous_check_out : $reservation->check_in;
        $departure = $extension ? $extension->requested_check_out : $reservation->check_out;

        $start = Carbon::parse($arrival->format('Y-m-d').' '.config('booking.check_in_time', '14:00'), $timezone);
        $end = Carbon::parse($departure->format('Y-m-d').' '.config('booking.check_out_time', '12:00'), $timezone);

        if ($extension) {
            // Le client est deja dans les lieux : la prolongation part de
            // l'heure de depart initialement prevue.
            $start = Carbon::parse($arrival->format('Y-m-d').' '.config('booking.check_out_time', '12:00'), $timezone);
        }

        return 'https://calendar.google.com/calendar/render?'.http_build_query([
            'action' => 'TEMPLATE',
            'text' => ($extension ? 'Prolongation de séjour au ' : 'Séjour au ').config('manoir.name').' ('.$this->apartmentLabel($reservation, withName: false).')',
            'dates' => $start->format('Ymd\THis').'/'.$end->format('Ymd\THis'),
            'ctz' => $timezone,
            // « Réservation de l'appartement VIP 3 du 14/12/26 au 16/12/26 ».
            'details' => sprintf(
                '%s de l\'appartement %s du %s au %s',
                $extension ? 'Prolongation' : 'Réservation',
                $reservation->room?->name ?: 'N°'.$reservation->room?->apartment_number,
                $arrival->format('d/m/y'),
                $departure->format('d/m/y'),
            ),
            'location' => (string) config('manoir.address'),
        ], '', '&', PHP_QUERY_RFC3986);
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

    /** « du 14/12/26 au 16/12/26 », pour distinguer deux demandes du meme jour dans l'objet. */
    private function shortPeriod(Reservation $reservation): string
    {
        return 'du '.$reservation->check_in->format('d/m/y').' au '.$reservation->check_out->format('d/m/y');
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
