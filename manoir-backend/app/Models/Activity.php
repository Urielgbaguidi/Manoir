<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity as BaseActivity;

/**
 * Ligne du journal d'activite, en lecture seule dans l'administration.
 */
class Activity extends BaseActivity
{
    /** Types d'elements suivis, sous le nom envoye au site. */
    public const TYPES = [
        'RESERVATION' => Reservation::class,
        'PROLONGATION' => StayExtension::class,
        'PAIEMENT' => Payment::class,
        'AVIS' => Review::class,
        'APPARTEMENT' => Room::class,
        'CATEGORIE' => RoomCategory::class,
        'COMPTE' => User::class,
        'INVITATION' => AdminInvitation::class,
    ];

    /**
     * Auteur et element charges d'avance, avec ce qu'il faut pour les nommer.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeWithNames(Builder $query): void
    {
        $query->with([
            'causer',
            'subject' => fn (MorphTo $subject) => $subject->morphWith([
                StayExtension::class => ['reservation:id,created_at'],
                Payment::class => ['reservation:id,created_at'],
                Review::class => ['reservation:id,created_at'],
            ]),
        ]);
    }

    /**
     * @param  Collection<int, int|null>  $apartments  id d'appartement => numero
     * @return array<string, mixed>
     */
    public function toJournalArray(Collection $apartments): array
    {
        $author = $this->causer;

        return [
            'id' => $this->id,
            'created_at' => $this->created_at,
            'event' => $this->event,
            'type' => array_search($this->subject_type, self::TYPES, true) ?: null,
            'subject' => $this->subjectName(),
            // Sans auteur : tache planifiee, webhook d'un prestataire ou
            // visiteur pas encore connecte.
            'author' => $author instanceof User
                ? ['name' => $author->name, 'is_admin' => $author->isAdmin()]
                : null,
            'changes' => $this->fieldChanges($apartments),
        ];
    }

    private function subjectName(): string
    {
        $subject = $this->subject;

        return match (true) {
            $subject instanceof Reservation => $subject->reference(),
            $subject instanceof StayExtension,
            $subject instanceof Payment,
            $subject instanceof Review => $subject->reservation?->reference() ?? "n° {$this->subject_id}",
            $subject instanceof Room => $subject->apartment_number
                ? "N°{$subject->apartment_number} · {$subject->name}"
                : $subject->name,
            $subject instanceof RoomCategory => $subject->label,
            $subject instanceof User => $subject->name,
            $subject instanceof AdminInvitation => $subject->email,
            // Element supprime : son nom, garde par la ligne du journal.
            default => $this->loggedName(),
        };
    }

    private function loggedName(): string
    {
        foreach (['old', 'attributes'] as $side) {
            $values = $this->properties->get($side, []);

            if ($name = $values['email'] ?? $values['name'] ?? null) {
                return (string) $name;
            }
        }

        return "n° {$this->subject_id}";
    }

    /**
     * @param  Collection<int, int|null>  $apartments
     * @return list<array{field: string, old: mixed, new: mixed}>
     */
    private function fieldChanges(Collection $apartments): array
    {
        $old = $this->properties->get('old', []);
        $new = $this->properties->get('attributes', []);
        $changes = [];

        foreach (array_keys($new + $old) as $field) {
            $before = $old[$field] ?? null;
            $after = $new[$field] ?? null;

            // A la creation, un champ laisse vide n'apprend rien.
            if ($before === null && $after === null) {
                continue;
            }

            if ($field === 'room_id') {
                $before = $before === null ? null : $apartments->get($before);
                $after = $after === null ? null : $apartments->get($after);
            }

            $changes[] = ['field' => $field, 'old' => $before, 'new' => $after];
        }

        return $changes;
    }
}
