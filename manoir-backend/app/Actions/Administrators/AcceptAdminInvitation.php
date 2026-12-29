<?php

declare(strict_types=1);

namespace App\Actions\Administrators;

use App\Exceptions\AccountMustNotExist;
use App\Exceptions\InvitationMustBeValid;
use App\Models\AdminInvitation;
use App\Models\User;
use App\Services\Auth\SecurityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Acceptation d'une invitation : le compte administrateur est cree avec le mot
 * de passe choisi, et l'invitation disparait.
 */
final readonly class AcceptAdminInvitation
{
    public function __construct(private SecurityLogger $securityLogger) {}

    /**
     * @throws AccountMustNotExist
     * @throws InvitationMustBeValid
     */
    public function handle(AdminInvitation $invitation, string $password): User
    {
        // Calcul lent : fait avant de poser le verrou.
        $passwordHash = Hash::make($password);

        $user = DB::transaction(function () use ($invitation, $passwordHash): ?User {
            // Relue sous verrou : un double envoi creerait deux fois le compte.
            $locked = AdminInvitation::whereKey($invitation->id)->lockForUpdate()->first();

            if (! $locked || $locked->isExpired()) {
                throw new InvitationMustBeValid;
            }

            $locked->delete();

            if (User::where('email', $locked->email)->exists()) {
                return null;
            }

            $user = User::create([
                'name' => $locked->fullName(),
                'email' => $locked->email,
                'password' => $passwordHash,
            ]);
            // L'adresse est prouvee par le lien du mail.
            $user->forceFill(['is_admin' => true, 'email_verified_at' => now()])->save();

            return $user;
        }, attempts: 3);

        // Refus leve apres la transaction : dedans, il retablirait l'invitation.
        if (! $user) {
            throw new AccountMustNotExist;
        }

        $this->securityLogger->info('admin.invitation_accepted', ['user_id' => $user->id]);

        return $user;
    }
}
