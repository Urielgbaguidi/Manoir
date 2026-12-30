<?php

namespace App\Models;

use App\Models\Concerns\TracksActivity;
use App\Services\CatalogueCache;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    use TracksActivity;

    /** Attributs notes au journal d'activite. */
    protected const LOGGED_ATTRIBUTES = [
        'name',
        'apartment_number',
        'type',
        'description',
        'max_occupants',
        'base_price',
        'deposit',
        'images',
        'videos',
        'equipments',
        'status',
    ];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'max_occupants',
        'apartment_number',
        'base_price',
        'deposit',
        'type',
        'images',
        'videos',
        'equipments',
        'status',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => app(CatalogueCache::class)->oublierCategories());
        static::deleted(fn () => app(CatalogueCache::class)->oublierCategories());
    }

    protected function casts(): array
    {
        return [
            'apartment_number' => 'integer',
            'images' => 'array',
            'videos' => 'array',
            'equipments' => 'array',
        ];
    }

    public function seasonalPrices(): HasMany
    {
        return $this->hasMany(SeasonalPrice::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function blocks(): HasMany
    {
        return $this->hasMany(RoomBlock::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * Appartements proposables a la reservation, dans l'ordre d'affichage.
     *
     * @param  Builder<Room>  $query
     */
    public function scopeBookable(Builder $query): void
    {
        $query->where('status', 'available')
            ->whereNotNull('apartment_number')
            ->orderBy('apartment_number')
            ->orderBy('id');
    }

    /**
     * Prix d'une nuit. Le tarif de l'appartement prime sur celui de sa
     * categorie : le client est facture au prix affiche sur la fiche.
     */
    public function pricePerNight(?RoomCategory $category): int
    {
        return (int) ($this->base_price ?: $category?->price_per_night ?: 0);
    }

    public function isAvailableForDates(string $checkIn, string $checkOut, ?int $excludeReservationId = null): bool
    {
        if ($this->status !== 'available') {
            return false;
        }

        // Occupations venues d'ailleurs que du site (agenda Google, travaux,
        // blocage manuel). Sans ce controle, une reservation prise au telephone
        // n'empeche pas un client de louer le meme appartement en ligne.
        if ($this->blocks()->overlapping($checkIn, $checkOut)->exists()) {
            return false;
        }

        $query = $this->reservations()
            ->holdingRoom()
            ->where(function ($query) use ($checkIn, $checkOut) {
                // whereDate est indispensable ici : avec un stockage qui ajoute
                // une heure, `check_out > $checkIn` etait vrai le jour du depart
                // et interdisait a un nouveau client d'arriver ce jour-la.
                $query->whereDate('check_in', '<', $checkOut)
                    ->whereDate('check_out', '>', $checkIn);
            });

        if ($excludeReservationId) {
            $query->where('id', '!=', $excludeReservationId);
        }

        if ($query->exists()) {
            return false;
        }

        // Prolongation validee mais pas encore payee : les nuits ajoutees
        // restent retenues jusqu'a l'echeance de paiement.
        return ! self::extensionHolds([$this->id])
            ->when($excludeReservationId, fn ($query) => $query->where('stay_extensions.reservation_id', '!=', $excludeReservationId))
            ->whereDate('stay_extensions.previous_check_out', '<', $checkOut)
            ->whereDate('stay_extensions.requested_check_out', '>', $checkIn)
            ->exists();
    }

    /**
     * Prolongations de ces appartements qui retiennent des nuits.
     *
     * @param  array<int, int>  $roomIds
     * @return Builder<StayExtension>
     */
    private static function extensionHolds(array $roomIds): Builder
    {
        return StayExtension::query()
            ->holdingForPayment()
            ->whereHas('reservation', fn ($query) => $query->whereIn('room_id', $roomIds));
    }

    /**
     * Etat d'occupation a venir, pour afficher un voyant vert ou rouge au client.
     *
     * Tient compte des deux sources : l'agenda Google (`room_blocks`) et les
     * reservations du site. Les periodes qui se touchent sont fusionnees, sinon
     * on annoncerait « libre le 28 » alors qu'un autre sejour commence ce jour-la.
     *
     * Seuls les sejours payes comptent : une demande validee mais pas encore
     * reglee retient ses nuits (voir isAvailableForDates) sans afficher
     * « Occupe jusqu'au ».
     *
     * @return array{status: string, occupied_until: string|null, free_until: string|null}
     */
    public function availabilitySummary(): array
    {
        return self::availabilitySummaries([$this->id => $this->status])[$this->id];
    }

    /**
     * Meme resume pour plusieurs appartements, sans requete supplementaire par
     * appartement.
     *
     * @param  array<int, string>  $statuses  statut de chaque appartement, par id
     * @return array<int, array{status: string, occupied_until: string|null, free_until: string|null}>
     */
    public static function availabilitySummaries(array $statuses): array
    {
        $aujourdhui = now()->startOfDay();
        $disponibles = array_keys($statuses, 'available', true);
        $periodes = self::periodesOccupeesPar($disponibles, $aujourdhui, payeesSeulement: true);

        $resumes = [];
        foreach (array_keys($statuses) as $id) {
            $resumes[$id] = isset($periodes[$id])
                ? self::resumeOccupation($periodes[$id], $aujourdhui)
                : ['status' => 'unavailable', 'occupied_until' => null, 'free_until' => null];
        }

        return $resumes;
    }

    /**
     * @param  array<int, array{0: Carbon, 1: Carbon}>  $periodes
     * @return array{status: string, occupied_until: string|null, free_until: string|null}
     */
    private static function resumeOccupation(array $periodes, Carbon $aujourdhui): array
    {
        // On avance tant que les periodes se suivent sans interruption.
        $curseur = $aujourdhui->copy();
        foreach ($periodes as [$debut, $fin]) {
            if ($debut->greaterThan($curseur)) {
                break;
            }

            if ($fin->greaterThan($curseur)) {
                $curseur = $fin->copy();
            }
        }

        if ($curseur->greaterThan($aujourdhui)) {
            return [
                'status' => 'occupied',
                'occupied_until' => $curseur->toDateString(),
                'free_until' => null,
            ];
        }

        // Libre aujourd'hui : jusqu'a quand ?
        $prochaine = collect($periodes)->first(fn ($p) => $p[0]->greaterThan($aujourdhui));

        return [
            'status' => 'free',
            'occupied_until' => null,
            'free_until' => $prochaine ? $prochaine[0]->toDateString() : null,
        ];
    }

    /**
     * Plus long creneau libre a l'interieur de la periode demandee.
     *
     * Quand aucun appartement n'est libre sur toute la duree voulue, renvoyer
     * simplement « indisponible » laisse le client sans issue : il ne sait pas
     * combien de nuits retirer. On lui propose donc ce qui est reellement
     * possible, appartement par appartement.
     *
     * @return array{starts_on: string, ends_on: string, nights: int}|null
     */
    public function longestFreeWindow(string $checkIn, string $checkOut): ?array
    {
        if ($this->status !== 'available') {
            return null;
        }

        $debut = CarbonImmutable::parse($checkIn)->startOfDay();
        $fin = CarbonImmutable::parse($checkOut)->startOfDay();

        if ($fin->lessThanOrEqualTo($debut)) {
            return null;
        }

        $occupations = collect($this->periodesOccupees(Carbon::parse($checkIn)->startOfDay()))
            ->map(fn ($p) => [CarbonImmutable::parse($p[0]), CarbonImmutable::parse($p[1])])
            ->filter(fn ($p) => $p[0]->lessThan($fin) && $p[1]->greaterThan($debut))
            ->sortBy(fn ($p) => $p[0]->getTimestamp())
            ->values();

        $meilleur = null;
        $curseur = $debut;

        // On parcourt les trous entre les occupations, puis la fin de periode.
        foreach ($occupations->push([$fin, $fin]) as [$occDebut, $occFin]) {
            $borne = $occDebut->greaterThan($fin) ? $fin : $occDebut;

            if ($borne->greaterThan($curseur)) {
                $nuits = (int) $curseur->diffInDays($borne);

                if ($nuits > 0 && ($meilleur === null || $nuits > $meilleur['nights'])) {
                    $meilleur = [
                        'starts_on' => $curseur->toDateString(),
                        'ends_on' => $borne->toDateString(),
                        'nights' => $nuits,
                    ];
                }
            }

            if ($occFin->greaterThan($curseur)) {
                $curseur = $occFin->greaterThan($fin) ? $fin : $occFin;
            }
        }

        return $meilleur;
    }

    /**
     * Periodes d'occupation a venir, triees, toutes sources confondues.
     *
     * @return array<int, array{0: Carbon, 1: Carbon}>
     */
    private function periodesOccupees(Carbon $depuis): array
    {
        return self::periodesOccupeesPar([$this->id], $depuis)[$this->id];
    }

    /**
     * @param  array<int, int>  $roomIds
     * @param  bool  $payeesSeulement  sans les nuits retenues en attente de paiement
     * @return array<int, array<int, array{0: Carbon, 1: Carbon}>>
     */
    private static function periodesOccupeesPar(array $roomIds, Carbon $depuis, bool $payeesSeulement = false): array
    {
        $periodes = array_fill_keys($roomIds, []);

        if ($roomIds === []) {
            return $periodes;
        }

        $jour = $depuis->toDateString();
        $ajouter = function (int $roomId, Carbon $debut, Carbon $fin) use (&$periodes): void {
            $periodes[$roomId][] = [$debut->copy()->startOfDay(), $fin->copy()->startOfDay()];
        };

        RoomBlock::whereIn('room_id', $roomIds)
            ->whereDate('ends_on', '>', $jour)
            ->get()
            ->each(fn (RoomBlock $bloc) => $ajouter($bloc->room_id, $bloc->starts_on, $bloc->ends_on));

        // Sejour paye : son depart suit deja les prolongations reglees.
        Reservation::whereIn('room_id', $roomIds)
            ->when(
                $payeesSeulement,
                fn (Builder $query) => $query->whereIn('status', ['CONFIRMEE', 'SEJOUR_PAYE']),
                fn (Builder $query) => $query->holdingRoom()
            )
            ->whereDate('check_out', '>', $jour)
            ->get()
            ->each(fn (Reservation $r) => $ajouter($r->room_id, $r->check_in, $r->check_out));

        if (! $payeesSeulement) {
            self::extensionHolds($roomIds)
                ->with('reservation:id,room_id')
                ->whereDate('stay_extensions.requested_check_out', '>', $jour)
                ->get()
                ->each(fn (StayExtension $e) => $ajouter($e->reservation->room_id, $e->previous_check_out, $e->requested_check_out));
        }

        foreach ($periodes as &$liste) {
            usort($liste, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        }

        return $periodes;
    }
}
