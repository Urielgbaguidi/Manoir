<?php

namespace App\Models;

use App\Models\Concerns\TracksActivity;
use Database\Factories\AdminInvitationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Invitation a rejoindre l'equipe d'administration.
 *
 * L'invite recoit un lien (valable 24 heures) pour choisir son mot de passe ;
 * son compte administrateur n'est cree qu'a ce moment-la. Une fois acceptee,
 * l'invitation est supprimee.
 */
class AdminInvitation extends Model
{
    /** @use HasFactory<AdminInvitationFactory> */
    use HasFactory, TracksActivity;

    /** Attributs notes au journal d'activite. */
    protected const LOGGED_ATTRIBUTES = [
        'email',
        'first_name',
        'last_name',
        'expires_at',
    ];

    /** Duree de validite du lien d'invitation. */
    public const DUREE_HEURES = 24;

    protected $fillable = ['email', 'first_name', 'last_name', 'token_hash', 'invited_by', 'expires_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * Cree (ou renouvelle) l'invitation et renvoie le jeton en clair, qui
     * n'existe que dans le mail.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(string $email, string $firstName, string $lastName, User $inviter): array
    {
        $token = bin2hex(random_bytes(32));

        $invitation = self::updateOrCreate(['email' => $email], [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'token_hash' => hash('sha256', $token),
            'invited_by' => $inviter->id,
            'expires_at' => now()->addHours(self::DUREE_HEURES),
        ]);

        return [$invitation, $token];
    }

    /**
     * Invitation valide pour ce couple adresse / jeton, ou null.
     */
    public static function findValid(string $email, string $token): ?self
    {
        $invitation = self::where('email', strtolower(trim($email)))->first();

        if (! $invitation || $invitation->isExpired()) {
            return null;
        }

        return hash_equals($invitation->token_hash, hash('sha256', strtolower($token))) ? $invitation : null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
