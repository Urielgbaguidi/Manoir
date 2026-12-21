<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Proxys de confiance
    |--------------------------------------------------------------------------
    |
    | Adresse du proxy TLS de l'hebergeur (plusieurs : separees par des
    | virgules). Lue par le middleware TrustProxies de Laravel.
    |
    | Par defaut, AUCUN proxy n'est approuve : l'adresse IP vient de
    | REMOTE_ADDR et ne peut pas etre falsifiee via X-Forwarded-For. En
    | production derriere un reverse proxy, renseigner TRUSTED_PROXIES avec
    | l'IP exacte de ce proxy, sinon les limiteurs de debit par IP deviennent
    | contournables. Ne jamais utiliser « * » sur une API accessible
    | directement.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
