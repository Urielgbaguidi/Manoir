<?php

/*
|--------------------------------------------------------------------------
| Paiement en ligne
|--------------------------------------------------------------------------
|
| Prestataire utilise pour les NOUVEAUX paiements : `moneroo`,
| `fedapay`, `kkiapay` ou `feexpay`.
| Un paiement deja commence reste suivi chez le prestataire qui l'a ouvert :
| changer cette valeur ne perd aucun paiement en cours.
|
*/

return [

    'provider' => strtolower((string) env('PAYMENT_PROVIDER', 'feexpay')),

];
