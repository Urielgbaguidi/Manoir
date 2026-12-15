<?php

/*
|--------------------------------------------------------------------------
| FedaPay (Checkout.js)
|--------------------------------------------------------------------------
|
| Documentation : https://docs.fedapay.com/fr/introduction/checkoutjs
|
| - Serveur : la transaction est creee avec la cle SECRETE. Le montant est
|   donc fixe ici, jamais par le navigateur, et le statut est toujours relu
|   aupres de FedaPay, en sandbox comme en live.
| - Navigateur : la fenetre officielle Checkout.js s'ouvre sur cette
|   transaction avec la cle PUBLIQUE, faite pour etre exposee.
|
*/

$environment = strtolower((string) env('FEDAPAY_ENVIRONMENT', 'sandbox')) === 'live' ? 'live' : 'sandbox';

return [

    // sandbox (tests, cles pk_sandbox_ / sk_sandbox_) ou live (pk_live_ / sk_live_).
    'environment' => $environment,

    'public_key' => env('FEDAPAY_PUBLIC_KEY'),

    // Ne quitte jamais le serveur.
    'secret_key' => env('FEDAPAY_SECRET_KEY'),

    'currency' => env('FEDAPAY_CURRENCY', 'XOF'),

    'base_url' => $environment === 'live'
        ? 'https://api.fedapay.com/v1'
        : 'https://sandbox-api.fedapay.com/v1',

    // popup : fenetre Checkout.js sur le site.
    // page : redirection vers la page de paiement hebergee par FedaPay, puis
    // retour sur la reservation.
    'checkout_mode' => strtolower((string) env('FEDAPAY_CHECKOUT_MODE', 'popup')) === 'page' ? 'page' : 'popup',

    'checkout_url' => env('FEDAPAY_CHECKOUT_URL', 'https://cdn.fedapay.com/checkout.js?v=1.1.7'),

    // Delai maximal d'un appel a FedaPay, en secondes.
    'timeout' => (int) env('FEDAPAY_TIMEOUT', 20),

    // Secret de signature du webhook (Dashboard FedaPay > Webhooks).
    'webhook_secret' => env('FEDAPAY_WEBHOOK_SECRET'),

    // Ecart tolere entre l'horodatage du webhook et l'heure du serveur (secondes).
    'webhook_tolerance' => (int) env('FEDAPAY_WEBHOOK_TOLERANCE', 300),

];
