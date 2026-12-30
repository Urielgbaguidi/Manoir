<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Interroge aussi le prestataire de paiement : un passage lent ne doit pas se
// superposer au suivant.
Schedule::command('reservations:check-expirations')->everyMinute()->withoutOverlapping(10);

// Fin de sejour : l'appartement se libere automatiquement le jour du depart.
Schedule::command('reservations:complete-stays')->everyFifteenMinutes()->withoutOverlapping();

// Rappel d'arrivee, une fois par sejour. Toutes les heures de la journee : un
// mail en echec, ou un serveur arrete a 9 h, est rattrape sans deranger la nuit.
Schedule::command('reservations:remind-arrivals')
    ->hourly()
    ->between('9:00', '19:00')
    ->withoutOverlapping();

// Agendas Google des appartements : les reservations prises hors du site
// doivent rendre l'appartement indisponible sans intervention manuelle.
// Toutes les 15 minutes : Google met de toute facon son flux iCal en cache,
// interroger plus souvent n'apporterait rien.
Schedule::command('calendar:sync')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Journal d'activite : un an d'historique (config/activitylog.php).
Schedule::command('activitylog:clean --force')->daily()->withoutOverlapping();
