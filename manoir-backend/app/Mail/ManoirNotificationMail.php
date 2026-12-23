<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Str;

/**
 * Mail transactionnel du Manoir (envoye par RequestMailer, juste apres la
 * reponse HTTP).
 *
 * Tout le contenu passe par Blade et est echappe : un nom ou un motif saisi
 * par un utilisateur ne peut pas injecter de HTML dans le mail. Aucun
 * document n'est joint : les PDF se telechargent par un lien signe.
 */
class ManoirNotificationMail extends Mailable
{
    /**
     * @param  array<int, string|array{label: string, text: string}>  $paragraphs  Un paragraphe avec libelle affiche le libelle en gras.
     * @param  array<string, string>  $details
     * @param  array{label: string, value: string, note?: string}|null  $highlight  Montant mis en avant.
     */
    public function __construct(
        public string $mailSubject,
        public string $title,
        public array $paragraphs,
        public array $details = [],
        public ?string $greeting = null,
        public ?string $actionUrl = null,
        public ?string $actionLabel = null,
        public ?array $highlight = null,
        public ?string $preheader = null,
        /** Lien secondaire, affiche sous le bouton (ex. ajout a l'agenda Google). */
        public ?string $secondaryActionUrl = null,
        public ?string $secondaryActionLabel = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    /**
     * Chaque mail est independant : sans cet identifiant unique, Gmail
     * regroupe deux mails au meme objet (deux demandes du meme jour ont la
     * meme reference MN+date) et masque le contenu repete. Le bouton visible
     * est alors celui du PREMIER mail, qui ouvre la mauvaise demande.
     */
    public function headers(): Headers
    {
        return new Headers(text: ['X-Entity-Ref-ID' => (string) Str::uuid()]);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.notification',
            with: [
                'title' => $this->title,
                'greeting' => $this->greeting,
                'paragraphs' => $this->paragraphs,
                'details' => $this->details,
                'actionUrl' => $this->actionUrl,
                'actionLabel' => $this->actionLabel,
                'highlight' => $this->highlight,
                'preheader' => $this->preheader,
                'secondaryActionUrl' => $this->secondaryActionUrl,
                'secondaryActionLabel' => $this->secondaryActionLabel,
            ],
        );
    }
}
