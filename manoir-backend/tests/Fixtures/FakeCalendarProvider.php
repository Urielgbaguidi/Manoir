<?php

namespace Tests\Fixtures;

use App\Contracts\Services\CalendarProvider;
use App\Models\Reservation;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * Agenda de test, en memoire : le test y note des occupations et regarde ce que
 * le site y ecrit.
 *
 * @phpstan-import-type Occupation from CalendarProvider
 */
final class FakeCalendarProvider implements CalendarProvider
{
    /** @var array<int, list<Occupation>|Throwable> agendas lus en direct */
    public array $live = [];

    /** @var array<int, list<Occupation>|Throwable> copies des agendas */
    public array $copied = [];

    /** @var list<Occupation> */
    public array $general = [];

    /** @var list<int> appartements lus, dans l'ordre */
    public array $read = [];

    /** @var list<array{reservation: int, event_id: string|null, check_out: string}> */
    public array $published = [];

    /** @var list<string> evenements retires */
    public array $removed = [];

    /** Le service ne prend plus aucune ecriture. */
    public bool $isDown = false;

    /** @var array<int, string> */
    public array $calendars = [];

    /** @var array<string, list<string>> agenda => adresses */
    public array $shares = [];

    /** Nombre d'agendas que le service accepte de creer. */
    public int $creationLimit = 100;

    private int $creations = 0;

    /**
     * @return Occupation
     */
    public static function occupation(string $checkIn, string $checkOut, string $id = 'e1', ?int $reservationId = null): array
    {
        return [
            'uid' => "{$id}@agenda.test",
            'summary' => 'Resa telephone',
            'check_in' => CarbonImmutable::parse($checkIn),
            'check_out' => CarbonImmutable::parse($checkOut),
            'event_id' => $id,
            'reservation_id' => $reservationId,
        ];
    }

    public function liveApartments(): array
    {
        return array_keys($this->live);
    }

    public function copiedApartments(): array
    {
        return array_keys($this->copied);
    }

    public function occupations(array $apartments, CarbonImmutable $from, bool $visitorIsWaiting = false): array
    {
        $this->read = [...$this->read, ...$apartments];

        return array_intersect_key($this->live, array_flip($apartments));
    }

    public function copiedOccupations(array $apartments): array
    {
        $this->read = [...$this->read, ...$apartments];

        return array_intersect_key($this->copied, array_flip($apartments));
    }

    public function generalOccupations(): array
    {
        return $this->general;
    }

    public function publish(Reservation $reservation): ?array
    {
        if ($this->isDown) {
            return null;
        }

        $id = $reservation->google_event_id ?? 'evt-'.$reservation->id;
        $this->published[] = [
            'reservation' => $reservation->id,
            'event_id' => $reservation->google_event_id,
            'check_out' => $reservation->check_out->toDateString(),
        ];

        return ['event_id' => $id, 'uid' => "{$id}@agenda.test"];
    }

    public function remove(int $apartment, string $eventId): bool
    {
        if ($this->isDown) {
            return false;
        }

        $this->removed[] = $eventId;

        return true;
    }

    public function calendars(): array
    {
        return $this->calendars;
    }

    public function createCalendar(int $apartment): ?string
    {
        throw_if($this->creations >= $this->creationLimit, new RuntimeException('Calendar usage limits exceeded.'));

        return 'agenda'.(++$this->creations);
    }

    public function rememberCalendars(array $calendars): void
    {
        $this->calendars = $calendars;
    }

    public function shareCalendar(string $calendar, string $email): bool
    {
        if (in_array($email, $this->shares[$calendar] ?? [], true)) {
            return false;
        }

        $this->shares[$calendar][] = $email;

        return true;
    }
}
