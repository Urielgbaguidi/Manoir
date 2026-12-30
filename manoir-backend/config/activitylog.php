<?php

use App\Models\Activity;

/*
|--------------------------------------------------------------------------
| Journal d'activite
|--------------------------------------------------------------------------
|
| Qui a cree, modifie ou supprime quoi. Les attributs notes sont declares dans
| chaque modele (constante LOGGED_ATTRIBUTES). Les autres reglages gardent la
| valeur par defaut du paquet spatie/laravel-activitylog.
|
*/

return [

    'enabled' => env('ACTIVITY_LOGGER_ENABLED', true),

    // `activitylog:clean`, lance chaque nuit, supprime les lignes plus anciennes.
    'delete_records_older_than_days' => 365,

    'activity_model' => Activity::class,

];
