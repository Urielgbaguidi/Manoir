<?php

declare(strict_types=1);

namespace App\Contracts\Services;

use App\Exceptions\CalendarMustBeShared;
use App\Models\Reservation;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Agendas de l'equipe, un par appartement (designe par son numero).
 *
 * Une occupation suit la convention du site : `check_out` est le jour du
 * depart, dont la nuit est libre. `reservation_id` designe la reservation de CE
 * site qui l'a ecrite ; null pour tout le reste.
 *
 * @phpstan-type Occupation array{uid: string, summary: string, check_in: CarbonImmutable, check_out: CarbonImmutable, event_id: string|null, reservation_id: int|null}
 * @phpstan-type PublishedStay array{event_id: string, uid: string|null}
 */
interface CalendarProvider
{
    /**
     * Appartements dont l'agenda se lit en direct.
     *
     * @return list<int>
     */
    public function liveApartments(): array;

    /**
     * Appartements dont l'agenda a une copie, qui peut avoir du retard.
     *
     * @return list<int>
     */
    public function copiedApartments(): array;

    /**
     * Occupations a venir, lues en direct. Un agenda illisible n'empeche pas de
     * lire les autres : son erreur prend la place de ses occupations
     * (CalendarMustBeShared s'il n'est pas partage avec le site).
     *
     * @param  list<int>  $apartments
     * @param  bool  $visitorIsWaiting  le client attend la reponse : abandonner vite
     * @return array<int, list<Occupation>|CalendarMustBeShared|Throwable>
     */
    public function occupations(array $apartments, CarbonImmutable $from, bool $visitorIsWaiting = false): array;

    /**
     * Meme lecture, dans les copies des agendas.
     *
     * @param  list<int>  $apartments
     * @return array<int, list<Occupation>|Throwable>
     */
    public function copiedOccupations(array $apartments): array;

    /**
     * Agenda general du Manoir, commun a tous les appartements.
     *
     * @return list<Occupation>
     */
    public function generalOccupations(): array;

    /**
     * Ajoute le sejour a l'agenda de son appartement, ou le met a jour s'il y
     * est deja. Null si l'agenda n'a pas pu etre modifie.
     *
     * @return PublishedStay|null
     */
    public function publish(Reservation $reservation): ?array;

    /** Vrai si l'evenement n'est plus dans l'agenda de l'appartement. */
    public function remove(int $apartment, string $eventId): bool;

    /**
     * Agendas deja ouverts pour les appartements.
     *
     * @return array<int, string> numero d'appartement => identifiant d'agenda
     */
    public function calendars(): array;

    /** Identifiant du nouvel agenda, ou null si aucun agenda ne peut etre ouvert. */
    public function createCalendar(int $apartment): ?string;

    /**
     * Garde les agendas a utiliser desormais.
     *
     * @param  array<int, string>  $calendars
     */
    public function rememberCalendars(array $calendars): void;

    /** Vrai si l'adresse vient de recevoir l'agenda, faux si elle l'avait deja. */
    public function shareCalendar(string $calendar, string $email): bool;
}
