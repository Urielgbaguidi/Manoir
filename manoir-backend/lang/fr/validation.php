<?php

/**
 * Messages de validation en francais.
 *
 * APP_LOCALE=fr ne suffit pas : sans ce fichier, Laravel retombe sur l'anglais
 * et affiche « The email has already been taken. » a des clients francophones.
 *
 * Seules les regles reellement utilisees par l'application sont traduites.
 */
return [
    'accepted' => 'Le champ :attribute doit être accepté.',
    'after' => 'Le champ :attribute doit être une date postérieure au :date.',
    'after_or_equal' => 'Le champ :attribute doit être une date postérieure ou égale au :date.',
    'before' => 'Le champ :attribute doit être une date antérieure au :date.',
    'between' => [
        'numeric' => 'Le champ :attribute doit être compris entre :min et :max.',
        'string' => 'Le champ :attribute doit contenir entre :min et :max caractères.',
    ],
    'confirmed' => 'La confirmation du champ :attribute ne correspond pas.',
    'date' => 'Le champ :attribute doit être une date valide.',
    'different' => 'Les champs :attribute et :other doivent être différents.',
    'email' => 'Le champ :attribute doit être une adresse email valide.',
    'exists' => 'Le champ :attribute sélectionné est invalide.',
    'file' => 'Le champ :attribute doit être un fichier.',
    'image' => 'Le champ :attribute doit être une image.',
    'in' => 'Le champ :attribute sélectionné est invalide.',
    'integer' => 'Le champ :attribute doit être un nombre entier.',
    'max' => [
        'file' => 'Le fichier :attribute ne peut pas dépasser :max kilo-octets.',
        'numeric' => 'Le champ :attribute ne peut pas être supérieur à :max.',
        'string' => 'Le champ :attribute ne peut pas dépasser :max caractères.',
    ],
    'mimes' => 'Le champ :attribute doit être un fichier de type : :values.',
    'min' => [
        'file' => 'Le fichier :attribute doit faire au moins :min kilo-octets.',
        'numeric' => 'Le champ :attribute doit être au moins :min.',
        'string' => 'Le champ :attribute doit contenir au moins :min caractères.',
    ],
    'numeric' => 'Le champ :attribute doit être un nombre.',
    'password' => [
        'letters' => 'Le mot de passe doit contenir au moins une lettre.',
        'numbers' => 'Le mot de passe doit contenir au moins un chiffre.',
        'uncompromised' => 'Ce mot de passe est apparu dans une fuite de données. Choisissez-en un autre.',
    ],
    'regex' => 'Le format du champ :attribute est invalide.',
    'required' => 'Le champ :attribute est obligatoire.',
    'required_if' => 'Le champ :attribute est obligatoire quand :other vaut :value.',
    'string' => 'Le champ :attribute doit être une chaîne de caractères.',
    'unique' => 'Cette valeur de :attribute est déjà utilisée.',
    'url' => 'Le champ :attribute doit être une URL valide.',

    /*
    |--------------------------------------------------------------------------
    | Messages sur mesure
    |--------------------------------------------------------------------------
    |
    | Un message generique laisse le client sans solution. Ceux-ci lui disent
    | quoi faire.
    |
    */

    'custom' => [
        'email' => [
            'unique' => 'Un compte existe déjà avec cette adresse email. Connectez-vous ou utilisez « Mot de passe oublié ».',
            'email' => 'Cette adresse email n\'est pas valide.',
        ],
        'password' => [
            'min' => 'Le mot de passe doit contenir au moins :min caractères.',
            'confirmed' => 'Les deux mots de passe ne correspondent pas.',
        ],
        'check_in' => [
            'after_or_equal' => 'La date d\'arrivée ne peut pas être dans le passé.',
        ],
        'check_out' => [
            'after' => 'La date de départ doit être postérieure à la date d\'arrivée.',
        ],
        'phone' => [
            'required' => 'Le numéro de téléphone est obligatoire.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Noms lisibles des champs
    |--------------------------------------------------------------------------
    */

    'attributes' => [
        'name' => 'nom',
        'email' => 'email',
        'phone' => 'téléphone',
        'country' => 'pays',
        'password' => 'mot de passe',
        'current_password' => 'mot de passe actuel',
        'password_confirmation' => 'confirmation du mot de passe',
        'check_in' => 'date d\'arrivée',
        'check_out' => 'date de départ',
        'guests' => 'nombre de voyageurs',
        'special_requests' => 'demandes spéciales',
        'code' => 'code',
        'category_type' => 'catégorie',
        'room_id' => 'appartement',
        'payment_method' => 'moyen de paiement',
        'phone_number' => 'numéro de téléphone',
        'admin_notes' => 'notes',
        'new_check_out' => 'nouvelle date de départ',
    ],
];
