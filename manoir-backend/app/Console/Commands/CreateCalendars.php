<?php

namespace App\Console\Commands;

use App\Models\Room;
use App\Services\GoogleCalendarClient;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;

/**
 * Cree un agenda Google par appartement, sans passer par Google Agenda.
 *
 * Relancable sans risque : un agenda deja configure ou deja cree avec ce compte
 * de service est repris, jamais double.
 */
class CreateCalendars extends Command
{
    protected $signature = 'calendar:create {email* : Adresse(s) Google qui recevront les agendas}';

    protected $description = 'Cree les agendas Google des appartements et les partage';

    public function handle(GoogleCalendarClient $google): int
    {
        $emails = array_values(array_unique((array) $this->argument('email')));

        foreach ($emails as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->error("Adresse invalide : {$email}");

                return self::FAILURE;
            }
        }

        if (! $google->estConfigure()) {
            $this->error('Cle du compte de service introuvable : la deposer dans storage/google-calendar.json.');

            return self::FAILURE;
        }

        $configures = (array) config('calendar_sync.write.calendars', []);
        $lignes = [];

        try {
            $agendas = $configures + $google->agendasCrees();

            foreach (Room::whereNotNull('apartment_number')->orderBy('apartment_number')->pluck('apartment_number') as $numero) {
                $nouveau = ! isset($agendas[$numero]);
                $agendas[$numero] ??= $google->creerAgenda($numero);
                // Range aussitot : une coupure ne fait rien perdre.
                $this->enregistrer($agendas);

                $partages = array_filter($emails, fn (string $email) => $google->partager($agendas[$numero], $email));
                $lignes[] = ["Appartement {$numero}", $nouveau ? 'cree' : 'deja la', $partages === [] ? 'deja fait' : implode(', ', $partages)];
            }
        } catch (RequestException $e) {
            $this->error('Google a refuse : '.($e->response->json('error.message') ?? 'HTTP '.$e->response->status()));
            $this->line('Ce qui a deja ete cree est garde : relancer la commande pour continuer.');

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if ($lignes !== []) {
                $this->table(['Agenda', 'Etat', 'Partage'], $lignes);
            }
        }

        $this->callSilently('config:clear');
        $this->info('Termine. Ouvrir les mails de Google pour ajouter chaque agenda a son compte.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $agendas
     */
    private function enregistrer(array $agendas): void
    {
        ksort($agendas);

        file_put_contents(
            (string) config('calendar_sync.write.calendars_file'),
            json_encode($agendas, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT),
            LOCK_EX
        );
    }
}
