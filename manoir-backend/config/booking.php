<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Acompte de reservation
    |--------------------------------------------------------------------------
    |
    | Part du sejour versee a l'avance pour bloquer la reservation. Elle se
    | DEDUIT du prix du sejour : le client verse l'acompte, puis le solde.
    | acompte + solde = prix total du sejour.
    |
    | Remplace l'ancienne « caution » calculee sur le nombre de jours separant
    | la demande de l'arrivee, qui produisait des montants sans rapport avec le
    | sejour (11,5 millions de caution pour 60 000 F de sejour).
    |
    */

    'deposit_rate' => (float) env('BOOKING_DEPOSIT_RATE', 0.30),

    /*
    |--------------------------------------------------------------------------
    | Duree maximale d'un sejour
    |--------------------------------------------------------------------------
    */

    'max_nights' => (int) env('BOOKING_MAX_NIGHTS', 90),

    /*
    |--------------------------------------------------------------------------
    | Nombre maximal de voyageurs par demande
    |--------------------------------------------------------------------------
    |
    | De 1 a ce maximum, quelle que soit la capacite de l'appartement : elle est
    | affichee au client, et l'administration tranche en validant la demande.
    | Meme valeur dans le formulaire (frontend, GuestsInput.tsx).
    |
    */

    'max_guests' => (int) env('BOOKING_MAX_GUESTS', 10),

    /*
    |--------------------------------------------------------------------------
    | Duree de blocage apres reservation
    |--------------------------------------------------------------------------
    |
    | Reserver retient l'appartement pendant ce delai, le temps que le client
    | regle son acompte. Passe l'echeance sans paiement, la reservation expire
    | et le logement repart a la location.
    |
    | Ce blocage remplace la validation par l'administration : le client n'a
    | plus a attendre une reponse, il paie et sa reservation est ferme.
    |
    */

    'hold_hours' => (int) env('BOOKING_HOLD_HOURS', 12),

    /*
    |--------------------------------------------------------------------------
    | Confirmation d'un paiement envoye avant l'heure limite
    |--------------------------------------------------------------------------
    |
    | Passe l'heure limite, plus aucun paiement ne peut etre lance. Un paiement
    | deja envoye (PAIEMENT_EN_COURS) continue de retenir les dates pendant ce
    | delai, en minutes, le temps que le prestataire reponde. Ensuite son statut
    | reel est relu une derniere fois, puis les dates sont liberees.
    |
    */

    'payment_confirmation_minutes' => (int) env('BOOKING_PAYMENT_CONFIRMATION_MINUTES', 5),

    /*
    |--------------------------------------------------------------------------
    | Heures d'arrivee et de depart
    |--------------------------------------------------------------------------
    |
    | Utilisees pour l'evenement que le client ajoute a son agenda Google
    | depuis le mail de confirmation (fuseau de l'application).
    |
    */

    'check_in_time' => env('BOOKING_CHECK_IN_TIME', '14:00'),
    'check_out_time' => env('BOOKING_CHECK_OUT_TIME', '12:00'),
];
