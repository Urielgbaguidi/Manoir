<?php

/*
|--------------------------------------------------------------------------
| Moneroo (page de paiement hebergee)
|--------------------------------------------------------------------------
|
| Documentation : https://docs.moneroo.io
|
| Le serveur cree le paiement avec la cle SECRETE, le client paie sur la page
| Moneroo, puis revient sur le site. Le statut est toujours relu aupres de
| Moneroo. Aucune cle n'est envoyee au navigateur.
|
*/

$sandbox = filter_var(env('MONEROO_SANDBOX', true), FILTER_VALIDATE_BOOL);

return [

    // Chez Moneroo, seule la cle decide entre test et argent reel. Cette valeur
    // sert de garde-fou : si elle ne correspond pas a la cle, rien n'est ouvert.
    'sandbox' => $sandbox,

    // Ne quitte jamais le serveur.
    'secret_key' => env('MONEROO_SECRET_KEY'),

    // La passerelle de test de Moneroo n'accepte que le dollar : la devise peut
    // donc changer en sandbox. Les paiements reels sont toujours en FCFA.
    'currency' => $sandbox ? strtoupper((string) (env('MONEROO_CURRENCY') ?: 'XOF')) : 'XOF',

    'base_url' => 'https://api.moneroo.io/v1',

    // Delai maximal d'un appel a Moneroo, en secondes.
    'timeout' => (int) env('MONEROO_TIMEOUT', 20),

    // Secret choisi a la creation du webhook (Moneroo > Developers > Webhooks).
    'webhook_secret' => env('MONEROO_WEBHOOK_SECRET'),

];
