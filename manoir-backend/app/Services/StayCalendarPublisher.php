<?php

namespace App\Services;

use App\Contracts\Services\CalendarProvider;
use App\Models\Reservation;

/**
 * Report des reservations du site dans les agendas du Manoir.
 *
 * Sens inverse de CalendarSyncService, qui lui importe l'agenda vers le site.
 * Regle absolue : une panne de l'agenda ne doit jamais faire echouer une
 * reservation payee. Toutes les erreurs sont donc journalisees, jamais
 * propagees.
 */
class StayCalendarPublisher
{
    /** Sejours payes : ils figurent dans l'agenda. */
    private const STATUTS_PUBLIES = ['CONFIRMEE', 'SEJOUR_PAYE'];

    /** Reservations qui ne bloquent plus l'appartement. */
    private const STATUTS_RETIRES = ['ANNULEE', 'REMBOURSEE', 'REFUSEE', 'EXPIREE'];

    public function __construct(private CalendarProvider $calendar) {}

    /**
     * Reporte la reservation dans l'agenda une fois la reponse envoyee : le
     * client n'attend pas l'agenda. En cas de panne, la synchronisation rattrape.
     *
     * La reservation est relue a ce moment-la : elle a pu etre annulee ou deja
     * publiee entre-temps, et un ancien etat laisserait un evenement en trop.
     */
    public function reporterApresReponse(Reservation $reservation): void
    {
        $id = $reservation->id;

        defer(function () use ($id): void {
            $actuelle = Reservation::with(['room', 'user'])->find($id);

            match (true) {
                in_array($actuelle?->status, self::STATUTS_PUBLIES, true) => $this->publier($actuelle),
                in_array($actuelle?->status, self::STATUTS_RETIRES, true) => $this->retirer($actuelle),
                default => null,
            };
        }, always: true);
    }

    /**
     * Cree ou met a jour l'evenement correspondant a la reservation.
     *
     * @return bool vrai si l'agenda est desormais a jour
     */
    public function publier(Reservation $reservation): bool
    {
        $publie = $this->calendar->publish($reservation);

        if ($publie === null) {
            return false;
        }

        $reservation->forceFill([
            'google_event_id' => $publie['event_id'],
            'google_ical_uid' => $publie['uid'],
            'google_synced_at' => now(),
        ])->save();

        return true;
    }

    /**
     * Publie les sejours payes qui n'ont pas encore d'evenement, ou dont
     * l'evenement n'a pas suivi une prolongation.
     *
     * L'ecriture immediate peut echouer : reseau lent, agenda injoignable,
     * delai depasse. Sans rattrapage, la reservation resterait invisible dans
     * l'agenda pour toujours, et l'equipe pourrait relouer la periode. Ce
     * balayage tourne a chaque synchronisation et repare tout seul.
     *
     * @return int nombre d'evenements publies
     */
    public function publierEnRetard(): int
    {
        $oubliees = Reservation::query()
            ->whereIn('status', self::STATUTS_PUBLIES)
            ->where(fn ($query) => $query->whereNull('google_event_id')->orWhereNull('google_synced_at'))
            // Le passe n'a plus besoin d'apparaitre : il ne bloque plus rien.
            ->whereDate('check_out', '>=', now()->toDateString())
            ->with(['room', 'user'])
            ->get();

        $publies = 0;

        foreach ($oubliees as $reservation) {
            if ($this->publier($reservation)) {
                $publies++;
            }
        }

        return $publies;
    }

    /**
     * Retire l'evenement : la periode se relibere dans l'agenda comme sur le
     * site, sans intervention manuelle.
     */
    public function retirer(Reservation $reservation): bool
    {
        if (! $reservation->google_event_id) {
            return false;
        }

        // Echec (agenda injoignable, refus) : on GARDE la reference. Sinon
        // l'evenement resterait dans l'agenda sans lien avec la reservation, la
        // synchronisation l'importerait comme une occupation exterieure et
        // l'appartement resterait bloque. retirerEnRetard() retentera.
        if (! $this->calendar->remove((int) $reservation->room?->apartment_number, $reservation->google_event_id)) {
            return false;
        }

        $reservation->forceFill([
            'google_event_id' => null,
            'google_ical_uid' => null,
            'google_synced_at' => now(),
        ])->save();

        return true;
    }

    /**
     * Retire les evenements encore presents pour des reservations qui ne
     * bloquent plus l'appartement (annulees, remboursees...) : rattrapage
     * d'une suppression qui a echoue au moment de l'annulation.
     *
     * @return int nombre d'evenements retires
     */
    public function retirerEnRetard(): int
    {
        $retires = 0;

        Reservation::query()
            ->whereIn('status', self::STATUTS_RETIRES)
            ->whereNotNull('google_event_id')
            ->with('room')
            ->get()
            ->each(function (Reservation $reservation) use (&$retires): void {
                if ($this->retirer($reservation)) {
                    $retires++;
                }
            });

        return $retires;
    }

    /**
     * Retire les evenements du site dont la reservation a ete supprimee de la
     * base. Rien n'est retire si la base n'a plus aucune reservation : apres un
     * accident, l'agenda serait la seule trace des sejours.
     *
     * @param  array<int, array<int, string>>  $evenements  numero d'appartement => identifiants d'evenement
     * @return int nombre d'evenements retires
     */
    public function retirerOrphelins(array $evenements): int
    {
        if ($evenements === [] || ! Reservation::exists()) {
            return 0;
        }

        $retires = 0;

        foreach ($evenements as $numero => $identifiants) {
            foreach ($identifiants as $identifiant) {
                $retires += $this->calendar->remove($numero, $identifiant) ? 1 : 0;
            }
        }

        return $retires;
    }
}
