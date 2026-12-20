<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Proxys de confiance
    |--------------------------------------------------------------------------
    |
    | Adresse du proxy TLS de l'hebergeur (plusieurs : separees par des
    | virgules). Lue par le middleware TrustProxies de Laravel. « * » fait
    | confiance a tout appelant : seulement si l'API n'est joignable que par
    | ce proxy, sinon l'adresse IP des visiteurs peut etre falsifiee.
    |
    */

    'proxies' => env('TRUSTED_PROXIES', '*'),

];
