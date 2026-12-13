<?php

/*
|--------------------------------------------------------------------------
| Etablissement
|--------------------------------------------------------------------------
|
| Coordonnees imprimees sur les documents PDF (recus, bons de sejour) et en
| pied des e-mails. Modifiables par le .env sans toucher au code.
|
*/

return [

    'name' => env('MANOIR_NAME', 'Le Manoir'),

    // Gerant : nom en en-tete du document et signataire.
    'manager_short' => env('MANOIR_MANAGER_SHORT', 'Luc A. AGOSSA'),
    'manager_full' => env('MANOIR_MANAGER_FULL', 'Luc Arsène AGOSSA'),

    'activity' => env('MANOIR_ACTIVITY', 'Location appartements'),

    'address' => env('MANOIR_ADDRESS', 'Immeuble ACXS, Rue de la Pharmacie Etoile, Cotonou, Bénin'),

    // Numeros separes par des virgules.
    'phones' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MANOIR_PHONES', '+229 0163112222,+229 0167482546'))
    ))),
];
