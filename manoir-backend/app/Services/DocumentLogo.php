<?php

namespace App\Services;

/**
 * Logo imprime sur les PDF (recus, bons, rapport de l'administration). Le
 * fichier est celui du backend : il ne depend pas du dossier du frontend, qui
 * peut etre heberge ailleurs.
 */
class DocumentLogo
{
    /** Image integree au document, ou `null` si le fichier manque. */
    public static function dataUri(): ?string
    {
        $path = resource_path('images/logo.jpg');

        return is_readable($path)
            ? 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($path))
            : null;
    }
}
