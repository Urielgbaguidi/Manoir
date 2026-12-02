<?php

namespace App\Notifications;

use App\Mail\ManoirNotificationMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Mail de reinitialisation de mot de passe.
 *
 * Le lien pointe vers le frontend Next.js (et non vers une route Laravel),
 * car c'est lui qui affiche le formulaire de nouveau mot de passe.
 */
class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(private string $token) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Meme mise en page que les autres mails du Manoir.
     */
    public function toMail(object $notifiable): ManoirNotificationMail
    {
        $minutes = config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        $url = rtrim(config('app.frontend_url'), '/')
            .'/auth/nouveau-mot-de-passe?token='.$this->token
            .'&email='.urlencode($notifiable->getEmailForPasswordReset());

        return (new ManoirNotificationMail(
            mailSubject: 'Réinitialisation de votre mot de passe',
            title: 'Réinitialisation de votre mot de passe',
            greeting: 'Bonjour '.$notifiable->name.',',
            paragraphs: [
                'Vous avez demandé à réinitialiser le mot de passe de votre compte Le Manoir. Ce lien est valable '.$minutes.' minutes.',
                'Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message. Votre mot de passe reste inchangé.',
            ],
            actionUrl: $url,
            actionLabel: 'Choisir un nouveau mot de passe',
        ))->to($notifiable->getEmailForPasswordReset());
    }
}
