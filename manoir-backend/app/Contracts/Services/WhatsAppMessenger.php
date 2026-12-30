<?php

declare(strict_types=1);

namespace App\Contracts\Services;

/** Envoi de messages WhatsApp aux clients. */
interface WhatsAppMessenger
{
    /**
     * Envoie un modele de message approuve par Meta. Ne leve jamais d'exception :
     * WhatsApp complete le mail, il ne bloque rien.
     *
     * @param  string  $phone  numero au format international (+229...)
     * @param  list<string>  $values  valeurs de {{1}}, {{2}}... dans l'ordre
     * @return bool message accepte par WhatsApp
     */
    public function sendTemplate(string $phone, string $template, array $values): bool;
}
