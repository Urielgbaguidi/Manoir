<?php

declare(strict_types=1);

namespace App\Services\WhatsAppMessengers;

use App\Contracts\Services\WhatsAppMessenger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * API officielle WhatsApp Cloud de Meta. Sans cles dans le .env, rien ne part.
 */
final readonly class MetaWhatsAppMessenger implements WhatsAppMessenger
{
    public function sendTemplate(string $phone, string $template, array $values): bool
    {
        $token = (string) config('services.whatsapp.token');
        $sender = (string) config('services.whatsapp.phone_number_id');

        if ($token === '' || $sender === '' || $phone === '') {
            return false;
        }

        try {
            // Aucun nouvel essai automatique : le client recevrait deux messages.
            $response = Http::baseUrl('https://graph.facebook.com/'.config('services.whatsapp.version'))
                ->withToken($token)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post("/{$sender}/messages", [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => ltrim($phone, '+'),
                    'type' => 'template',
                    'template' => [
                        'name' => $template,
                        'language' => ['code' => 'fr'],
                        'components' => [[
                            'type' => 'body',
                            // Meta refuse les retours a la ligne dans une valeur.
                            'parameters' => array_map(
                                fn (string $value): array => ['type' => 'text', 'text' => Str::squish($value)],
                                $values
                            ),
                        ]],
                    ],
                ]);
        } catch (ConnectionException) {
            Log::warning('WhatsApp injoignable.');

            return false;
        }

        if ($response->failed()) {
            // Ni numero ni jeton dans le journal : seulement le code d'erreur de Meta.
            Log::warning('Message WhatsApp refuse.', [
                'status' => $response->status(),
                'code' => $response->json('error.code'),
            ]);

            return false;
        }

        return true;
    }
}
