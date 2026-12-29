<?php

namespace App\Services;

use App\Contracts\Services\CalendarProvider;
use App\Exceptions\CalendarMustBeShared;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomBlock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Importe les agendas de l'equipe (un par appartement) dans `room_blocks`, pour que
 * les reservations prises hors du site rendent l'appartement indisponible.
 *
 * Deux sources :
 * - l'agenda lui-meme, relu en direct avant chaque reponse sur une
 *   disponibilite : voir actualiser() ;
 * - a defaut, sa copie, qui peut avoir du retard : elle n'est relue qu'en
 *   arriere-plan.
 *
 * @phpstan-import-type Occupation from CalendarProvider
 */
class CalendarSyncService
{
    /** Horodatage de la derniere synchronisation complete. */
    private const CLE_DERNIERE_SYNCHRO = 'calendar-sync:last-full';

    /** Delai avant de relire un agenda en panne pour une simple consultation. */
    private const PAUSE_APRES_ECHEC = 30;

    /** Au-dela d'un jour, une lecture est trop ancienne pour etre affichee. */
    private const AGE_MAX_AFFICHAGE = 86400;

    /** @var array<int, array<int, string>> evenements du site sans reservation, par appartement */
    private array $orphelins = [];

    public function __construct(private CalendarProvider $calendar, private StayCalendarPublisher $publisher) {}

    /**
     * Relit les agendas en direct AVANT de repondre sur une
     * disponibilite. Les donnees lues il y a moins de `$ageMax` secondes sont
     * gardees ; 0 exige une lecture faite pendant cette requete.
     *
     * Ne leve jamais d'erreur : si l'agenda ne repond pas, le site se fie a la
     * derniere lecture connue plutot que de fermer les reservations.
     */
    public function actualiser(int $ageMax = 0): void
    {
        $seuil = microtime(true) - $ageMax;

        try {
            if ($this->agendasPerimes($seuil, $ageMax) === []) {
                return;
            }

            // Plusieurs visiteurs au meme instant : le premier lit l'agenda, les
            // suivants attendent et profitent de sa lecture.
            Cache::lock('calendar-live', 60)->block(8, function () use ($seuil, $ageMax): void {
                $agendas = $this->agendasPerimes($seuil, $ageMax);

                if ($agendas !== []) {
                    $this->importerEnDirect($agendas, visiteurAttend: true);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Lecture directe des agendas impossible : '.$e->getMessage());
        }
    }

    /**
     * Meme relecture, faite apres l'envoi de la reponse : le visiteur voit
     * aussitot la derniere occupation connue, la visite suivante voit la
     * nouvelle. Reserve a l'affichage, jamais a une decision.
     *
     * Rien de recent a montrer (premiere lecture, site reste sans visite) : on
     * lit l'agenda avant de repondre.
     */
    public function actualiserApresReponse(int $ageMax): void
    {
        $maintenant = microtime(true);

        if ($this->agendasPerimes($maintenant - $ageMax, $ageMax) === []) {
            return;
        }

        $tropAnciens = $this->agendasPerimes($maintenant - self::AGE_MAX_AFFICHAGE, self::AGE_MAX_AFFICHAGE);

        if (count($tropAnciens) === count($this->calendar->liveApartments())) {
            $this->actualiser($ageMax);

            return;
        }

        app()->terminating(fn () => $this->actualiser($ageMax));
    }

    /**
     * Appartements dont l'agenda est a relire.
     *
     * @return list<int>
     */
    private function agendasPerimes(float $seuil, int $ageMax): array
    {
        return array_values(array_filter(
            $this->calendar->liveApartments(),
            fn (int $numero) => (float) Cache::get("calendar-live:last:{$numero}", 0) < $seuil
                && ($ageMax === 0 || ! Cache::has("calendar-live:failed:{$numero}"))
        ));
    }

    /**
     * @param  list<int>  $agendas
     * @return array<int, array{crees: int, majs: int, supprimes: int, ignores: int}|\Throwable>
     */
    private function importerEnDirect(array $agendas, bool $visiteurAttend = false): array
    {
        // Heure du debut : un evenement ajoute pendant la lecture peut manquer.
        $lu = microtime(true);
        $depuis = $this->debutFenetre();
        $resultats = [];
        $this->orphelins = [];

        foreach ($this->calendar->occupations($agendas, $depuis, $visiteurAttend) as $numero => $occupations) {
            try {
                if ($occupations instanceof \Throwable) {
                    throw $occupations;
                }

                $resultats[$numero] = $this->importerAppartement($numero, $occupations, $depuis);
                Cache::put("calendar-live:last:{$numero}", $lu, now()->addDays(7));
                Cache::forget("calendar-live:failed:{$numero}");
            } catch (\Throwable $e) {
                $resultats[$numero] = $e;
                Cache::put("calendar-live:failed:{$numero}", true, self::PAUSE_APRES_ECHEC);
                Log::error("Lecture directe de l'agenda appartement {$numero} : ".$e->getMessage());
            }
        }

        return $resultats;
    }

    private function debutFenetre(): CarbonImmutable
    {
        return CarbonImmutable::today()->subDays((int) config('calendar_sync.past_days', 7));
    }

    /**
     * Resynchronise TOUS les agendas quand les donnees ont vieilli, sans faire
     * attendre le visiteur.
     *
     * Le travail part apres l'envoi de la reponse. Les huit agendas sont
     * telecharges en parallele : l'attente se resume au plus lent, ce qui rend
     * une synchronisation complete abordable a chaque visite.
     *
     * Ce mecanisme remplace la tache planifiee, absente de l'hebergement
     * gratuit. Le declencheur externe (POST /api/calendar/sync) reste utile
     * pour rafraichir meme sans visiteur.
     */
    public function synchroniserSiObsolete(): void
    {
        if ($this->calendar->copiedApartments() === [] && $this->calendar->liveApartments() === []) {
            return;
        }

        $derniere = Cache::get(self::CLE_DERNIERE_SYNCHRO);

        if ($derniere !== null
            && CarbonImmutable::parse($derniere)->diffInMinutes(now()) < (int) config('calendar_sync.stale_after_minutes', 15)) {
            return;
        }

        // Empeche dix visiteurs simultanes de lancer dix synchronisations.
        $verrou = Cache::lock('calendar-sync', 180);

        if (! $verrou->get()) {
            return;
        }

        app()->terminating(function () use ($verrou) {
            try {
                $this->synchroniser();
            } catch (\Throwable $e) {
                Log::error('Rafraichissement differe des agendas : '.$e->getMessage());
            } finally {
                $verrou->release();
            }
        });
    }

    private function marquerSynchronise(int $numero): void
    {
        Cache::put($this->cleFraicheur($numero), now()->toIso8601String(), now()->addDays(7));
        Cache::put(self::CLE_DERNIERE_SYNCHRO, now()->toIso8601String(), now()->addDays(7));
    }

    private function cleFraicheur(int $numero): string
    {
        return "calendar-sync:last:{$numero}";
    }

    /**
     * @return array<string, mixed> rapport de synchronisation
     */
    public function synchroniser(): array
    {
        $rapport = [
            'appartements' => [],
            'crees' => 0,
            'majs' => 0,
            'supprimes' => 0,
            'erreurs' => [],
        ];

        $depuis = $this->debutFenetre();
        $enCopie = $this->calendar->copiedApartments();

        foreach ($this->synchroniserEnDirect() as $numero => $resultat) {
            // Agenda pas encore partage avec le site : sa copie, si elle existe,
            // prend le relais. Pour une simple panne, non : son contenu en
            // retard effacerait des occupations recentes.
            if ($resultat instanceof CalendarMustBeShared && in_array($numero, $enCopie, true)) {
                continue;
            }

            $enCopie = array_values(array_diff($enCopie, [$numero]));

            if ($resultat instanceof \Throwable) {
                $rapport['erreurs'][$numero] = $resultat->getMessage();

                continue;
            }

            $this->marquerSynchronise($numero);
            $this->ajouterAuRapport($rapport, $numero, $resultat, 'API');
        }

        $copies = $enCopie === [] ? [] : $this->calendar->copiedOccupations($enCopie);

        foreach ($enCopie as $numero) {
            try {
                $occupations = $copies[$numero] ?? throw new \RuntimeException('Aucune reponse de cet agenda.');

                if ($occupations instanceof \Throwable) {
                    throw $occupations;
                }

                $resultat = $this->importerAppartement($numero, $occupations, $depuis);
                $this->marquerSynchronise($numero);
                $this->ajouterAuRapport($rapport, $numero, $resultat, 'iCal');
            } catch (\Throwable $e) {
                $rapport['erreurs'][$numero] = $e->getMessage();
                Log::error("Synchronisation agenda appartement {$numero} : ".$e->getMessage());
            }
        }

        // Rattrapage du sens inverse : un sejour paye dont l'ecriture a echoue
        // (reseau lent, agenda injoignable) resterait invisible dans l'agenda
        // pour toujours, et l'equipe pourrait relouer la periode. Isole des
        // erreurs de lecture : un agenda en panne ne doit pas empecher la
        // reparation des autres.
        try {
            $rapport['publies'] = $this->publisher->publierEnRetard();
        } catch (\Throwable $e) {
            $rapport['publies'] = 0;
            Log::error('Rattrapage des ecritures agenda : '.$e->getMessage());
        }

        // Meme rattrapage pour les annulations : un evenement qui n'a
        // pas pu etre supprime garderait la periode barree dans l'agenda alors que
        // l'appartement est de nouveau libre sur le site.
        try {
            $rapport['retires'] = $this->publisher->retirerEnRetard()
                + $this->publisher->retirerOrphelins($this->orphelins);
        } catch (\Throwable $e) {
            $rapport['retires'] = 0;
            Log::error('Rattrapage des suppressions agenda : '.$e->getMessage());
        }

        return $rapport;
    }

    /**
     * Meme verrou que la lecture directe : une lecture plus ancienne ne doit
     * pas ecraser une plus recente.
     *
     * @return array<int, array{crees: int, majs: int, supprimes: int, ignores: int}|\Throwable>
     */
    private function synchroniserEnDirect(): array
    {
        $agendas = $this->calendar->liveApartments();

        if ($agendas === []) {
            return [];
        }

        try {
            return Cache::lock('calendar-live', 60)->block(30, fn () => $this->importerEnDirect($agendas));
        } catch (LockTimeoutException) {
            return array_fill_keys($agendas, new \RuntimeException('Une autre lecture des agendas est en cours.'));
        }
    }

    /**
     * @param  array<string, mixed>  $rapport
     * @param  array{crees: int, majs: int, supprimes: int, ignores: int}  $resultat
     */
    private function ajouterAuRapport(array &$rapport, int $numero, array $resultat, string $source): void
    {
        $rapport['appartements'][$numero] = [...$resultat, 'source' => $source];
        $rapport['crees'] += $resultat['crees'];
        $rapport['majs'] += $resultat['majs'];
        $rapport['supprimes'] += $resultat['supprimes'];
    }

    /**
     * Transforme les occupations deja lues en blocages de disponibilite. En une
     * seule transaction : personne ne voit l'appartement libre entre-temps.
     *
     * @param  list<Occupation>  $occupations
     * @return array{crees: int, majs: int, supprimes: int, ignores: int}
     */
    private function importerAppartement(int $numero, array $occupations, CarbonImmutable $depuis): array
    {
        return DB::transaction(fn () => $this->remplacerBlocages($numero, $occupations, $depuis));
    }

    /**
     * @param  list<Occupation>  $occupations
     * @return array{crees: int, majs: int, supprimes: int, ignores: int}
     */
    private function remplacerBlocages(int $numero, array $occupations, CarbonImmutable $depuis): array
    {
        $room = Room::where('apartment_number', $numero)->first();

        if (! $room) {
            throw new \RuntimeException("Aucun appartement n{$numero} en base.");
        }

        // Evenements que le site a lui-meme ecrits dans l'agenda. Les reimporter
        // comme occupations exterieures bloquerait l'appartement deux fois pour
        // le meme sejour, et le blocage survivrait a l'annulation puisque rien
        // ne le rattacherait a la reservation.
        $lesNotres = Reservation::whereNotNull('google_ical_uid')
            ->where('room_id', $room->id)
            ->pluck('google_ical_uid')
            ->flip();

        // Un meme evenement peut figurer dans plusieurs agendas (tout le
        // batiment reserve) : chaque appartement doit garder son blocage.
        $ailleurs = RoomBlock::where('source', RoomBlock::SOURCE_GOOGLE)
            ->where('room_id', '!=', $room->id)
            ->whereIn('external_id', array_column($occupations, 'uid'))
            ->pluck('external_id')
            ->flip();

        // Reservations supprimees de la base alors que leur evenement est reste
        // dans l'agenda : elles n'occupent plus l'appartement.
        $references = array_filter(array_column($occupations, 'reservation_id'));
        $supprimees = array_diff($references, Reservation::whereKey($references)->pluck('id')->all());

        $crees = $majs = $ignores = 0;
        $uidsVus = [];

        foreach ($occupations as $occupation) {
            if ($lesNotres->has($occupation['uid'])) {
                $ignores++;

                continue;
            }

            if (in_array($occupation['reservation_id'], $supprimees, true)) {
                $this->orphelins[$numero][] = $occupation['event_id'];
                $ignores++;

                continue;
            }

            // Le passe n'influence plus la disponibilite.
            if ($occupation['check_out']->lessThan($depuis)) {
                $ignores++;

                continue;
            }

            $identifiant = $ailleurs->has($occupation['uid']) ? $occupation['uid'].'#'.$numero : $occupation['uid'];
            $uidsVus[] = $identifiant;

            $bloc = RoomBlock::firstOrNew([
                'source' => RoomBlock::SOURCE_GOOGLE,
                'external_id' => $identifiant,
            ]);

            $existait = $bloc->exists;

            $bloc->fill([
                'room_id' => $room->id,
                'starts_on' => $occupation['check_in']->toDateString(),
                'ends_on' => $occupation['check_out']->toDateString(),
                'summary' => mb_substr($occupation['summary'], 0, 255) ?: null,
                'synced_at' => now(),
            ]);

            if (! $existait) {
                $bloc->save();
                $crees++;
            } elseif ($bloc->isDirty(['room_id', 'starts_on', 'ends_on', 'summary'])) {
                $bloc->save();
                $majs++;
            } else {
                $bloc->save(); // rafraichit synced_at
            }
        }

        // Un evenement supprime de l'agenda ne doit plus bloquer. On ne touche
        // qu'aux blocages de CET appartement, issus de Google, et dans la
        // fenetre synchronisee : l'historique reste intact.
        $supprimes = RoomBlock::where('source', RoomBlock::SOURCE_GOOGLE)
            ->where('room_id', $room->id)
            ->whereDate('ends_on', '>=', $depuis->toDateString())
            ->when($uidsVus !== [], fn ($q) => $q->whereNotIn('external_id', $uidsVus))
            ->delete();

        return compact('crees', 'majs', 'supprimes', 'ignores');
    }

    /**
     * Evenements futurs de l'agenda general « LE MANOIR ».
     *
     * Cet agenda melange des reservations multi-appartements et des elements
     * qui n'en sont pas. Rien n'en est bloque automatiquement : deduire d'une
     * phrase libre quels appartements sont concernes rendrait indisponibles
     * plusieurs logements sur une supposition. On se contente de signaler.
     *
     * @return array<int, array{summary: string, starts_on: string, ends_on: string, couvert_par: array<int, int>}>
     */
    public function controlerAgendaGeneral(): array
    {
        $aujourdhui = CarbonImmutable::today();
        $signalements = [];

        foreach ($this->calendar->generalOccupations() as $occupation) {
            if ($occupation['check_out']->lessThan($aujourdhui) || trim($occupation['summary']) === '') {
                continue;
            }

            $couvert = DB::table('room_blocks')
                ->join('rooms', 'rooms.id', '=', 'room_blocks.room_id')
                ->whereDate('room_blocks.starts_on', '<', $occupation['check_out']->toDateString())
                ->whereDate('room_blocks.ends_on', '>', $occupation['check_in']->toDateString())
                ->pluck('rooms.apartment_number')
                ->unique()
                ->sort()
                ->values()
                ->all();

            $signalements[] = [
                'summary' => $occupation['summary'],
                'starts_on' => $occupation['check_in']->toDateString(),
                'ends_on' => $occupation['check_out']->toDateString(),
                'couvert_par' => $couvert,
            ];
        }

        return $signalements;
    }
}
