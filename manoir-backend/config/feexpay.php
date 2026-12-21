<?php

/*
|--------------------------------------------------------------------------
| FeexPay (API v2)
|--------------------------------------------------------------------------
|
| Documentation : https://docs.feexpay.me/?section=javascript-sdk&version=v2
|
| - Navigateur : fenetre du SDK JavaScript officiel (`FeexPayButton`). Il
|   exige la cle API (`token`) : elle n'est JAMAIS ecrite dans le code,
|   seulement dans ce `.env`, et l'API ne la remet qu'au client authentifie
|   qui paie une reservation validee, avec les informations de son compte
|   (nom, prenom, e-mail, telephone) qui pre-remplissent la fenetre.
| - Serveur (LIVE) : chaque paiement est verifie aupres de FeexPay
|   (GET /api/transactions/public/single/status/{reference}).
| - SANDBOX : le SDK officiel interroge l'API de PRODUCTION (boutique sandbox
|   inconnue) et simule le paiement. On sert donc une copie dont seule l'URL
|   de l'API est remplacee (public/feexpay-sdk/sandbox.js cote frontend), et
|   le resultat annonce par le SDK est retenu (test uniquement).
|
*/

$mode = strtoupper((string) env('FEEXPAY_MODE', 'SANDBOX'));
$mode = in_array($mode, ['SANDBOX', 'LIVE'], true) ? $mode : 'SANDBOX';

// En production, le resultat annonce par le navigateur n'est jamais une
// preuve de paiement : forcer LIVE empeche un FEEXPAY_MODE oublie ou erronne
// de faire valider des paiements simules sans appel serveur au prestataire.
if (env('APP_ENV') === 'production') {
    $mode = 'LIVE';
}

return [

    // SANDBOX (tests, cle `test_key_...`) ou LIVE (production).
    'mode' => $mode,

    // Cle API de la boutique (Dashboard FeexPay > Cles API), jamais dans le code.
    'api_key' => env('FEEXPAY_API_KEY'),

    // Identifiant public de la boutique (champ `id` du SDK, `shop` de l'API).
    'shop_id' => env('FEEXPAY_SHOP_ID'),

    'currency' => env('FEEXPAY_CURRENCY', 'XOF'),

    // Script du SDK JavaScript : officiel en LIVE, copie sandbox en SANDBOX.
    'sdk_url' => $mode === 'LIVE'
        ? env('FEEXPAY_SDK_URL', 'https://api-v2.feexpay.me/feexpay-javascript-sdk/index.js')
        : env('FEEXPAY_SANDBOX_SDK_URL', '/feexpay-sdk/sandbox.js'),

    'base_url' => $mode === 'LIVE'
        ? env('FEEXPAY_LIVE_URL', 'https://api-v2.feexpay.me')
        : env('FEEXPAY_SANDBOX_URL', 'https://sandbox-api.feexpay.me'),

    // Delai maximal d'un appel a FeexPay, en secondes.
    'timeout' => (int) env('FEEXPAY_TIMEOUT', 30),

    // Nouvelles tentatives apres une coupure reseau (verification uniquement).
    'retries' => (int) env('FEEXPAY_RETRIES', 2),

    // Secret de signature HMAC du webhook (Dashboard FeexPay > Webhook).
    // Format `fxp_whsec_...`, affiche une seule fois a la creation.
    'webhook_secret' => env('FEEXPAY_WEBHOOK_SECRET'),

    // Tolerance entre l'horodatage du webhook et l'heure du serveur (secondes).
    'webhook_tolerance' => (int) env('FEEXPAY_WEBHOOK_TOLERANCE', 300),
];
