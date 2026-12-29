<?php

declare(strict_types=1);

namespace App\Services\CalendarProviders;

use App\Contracts\Services\CalendarProvider;
use App\Models\Reservation;
use Carbon\CarbonImmutable;

/** Sans agenda : aucune occupation exterieure, rien n'est publie. */
final readonly class NullCalendarProvider implements CalendarProvider
{
    public function liveApartments(): array
    {
        return [];
    }

    public function copiedApartments(): array
    {
        return [];
    }

    public function occupations(array $apartments, CarbonImmutable $from, bool $visitorIsWaiting = false): array
    {
        return [];
    }

    public function copiedOccupations(array $apartments): array
    {
        return [];
    }

    public function generalOccupations(): array
    {
        return [];
    }

    public function publish(Reservation $reservation): ?array
    {
        return null;
    }

    public function remove(int $apartment, string $eventId): bool
    {
        return false;
    }

    public function calendars(): array
    {
        return [];
    }

    public function createCalendar(int $apartment): ?string
    {
        return null;
    }

    public function rememberCalendars(array $calendars): void
    {
        //
    }

    public function shareCalendar(string $calendar, string $email): bool
    {
        return false;
    }
}
