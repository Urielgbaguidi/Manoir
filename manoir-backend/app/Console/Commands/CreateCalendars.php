<?php

namespace App\Console\Commands;

use App\Contracts\Services\CalendarProvider;
use App\Models\Room;
use Illuminate\Console\Command;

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

    public function handle(CalendarProvider $calendar): int
    {
        $emails = array_values(array_unique((array) $this->argument('email')));

        foreach ($emails as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->error("Adresse invalide : {$email}");

                return self::FAILURE;
            }
        }

        $lignes = [];

        try {
            $agendas = $calendar->calendars();

            foreach (Room::whereNotNull('apartment_number')->orderBy('apartment_number')->pluck('apartment_number') as $numero) {
                $nouveau = ! isset($agendas[$numero]);
                $agendas[$numero] ??= $calendar->createCalendar($numero)
                    ?? throw new \RuntimeException('Aucun agenda ne peut etre cree dans cet environnement.');
                // Range aussitot : une coupure ne fait rien perdre.
                $calendar->rememberCalendars($agendas);

                $partages = array_filter($emails, fn (string $email) => $calendar->shareCalendar($agendas[$numero], $email));
                $lignes[] = ["Appartement {$numero}", $nouveau ? 'cree' : 'deja la', $partages === [] ? 'deja fait' : implode(', ', $partages)];
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            if ($lignes !== []) {
                $this->line('Ce qui a deja ete cree est garde : relancer la commande pour continuer.');
            }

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
}
