<?php

/*
|--------------------------------------------------------------------------
| KkiaPay (widget JavaScript officiel)
|--------------------------------------------------------------------------
|
| Documentation : https://docs.kkiapay.me/v1/plugin-et-sdk/sdk-javascript
|
| - Navigateur : le widget officiel cree la transaction avec la cle PUBLIQUE,
|   faite pour etre exposee.
| - Serveur : chaque transaction annoncee est relue chez KkiaPay, en
|   sandbox comme en live, avant de valider un paiement. La cle publique suffit
|   en sandbox ; les trois cles sont obligatoires en live.
|
*/

// Seule la valeur exacte `false` ouvre le mode reel.
$sandbox = filter_var(env('KKIAPAY_SANDBOX', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;

return [

    'sandbox' => $sandbox,

    'public_key' => env('KKIAPAY_PUBLIC_KEY'),

    // Ne quittent jamais le serveur.
    'private_key' => env('KKIAPAY_PRIVATE_KEY'),
    'secret' => env('KKIAPAY_SECRET'),

    'base_url' => $sandbox ? 'https://api-sandbox.kkiapay.me' : 'https://api.kkiapay.me',

    'widget_url' => 'https://cdn.kkiapay.me/k.js',

    // Delai maximal d'un appel a KkiaPay, en secondes.
    'timeout' => (int) env('KKIAPAY_TIMEOUT', 20),

    // « Hash secret » choisi en creant le webhook dans le tableau de bord.
    'webhook_secret' => env('KKIAPAY_WEBHOOK_SECRET'),

];
