<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\AuthSessionManager;
use App\Services\Auth\SecurityLogger;
use App\Services\Auth\TwoFactorAuthenticator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Depannage : telephone ET codes de secours perdus. Reservee a qui a acces au
 * serveur. Un administrateur devra reactiver la double authentification a sa
 * prochaine visite.
 */
#[Signature('auth:reset-two-factor {email : Adresse du compte a debloquer}')]
#[Description('Retire la double authentification d\'un compte (telephone et codes de secours perdus) et deconnecte ses appareils.')]
class ResetTwoFactor extends Command
{
    public function handle(TwoFactorAuthenticator $twoFactor, AuthSessionManager $sessions, SecurityLogger $securityLogger): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("Aucun compte avec l'adresse {$email}.");

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled()) {
            $this->warn("La double authentification n'est pas active sur ce compte.");

            return self::SUCCESS;
        }

        if (! $this->confirm("Retirer la double authentification de {$user->name} ({$email}) ?")) {
            $this->line('Rien n\'a ete modifie.');

            return self::FAILURE;
        }

        $twoFactor->disable($user);
        $sessions->revokeAll($user, 'two_factor_reset');
        $securityLogger->warning('account.two_factor_reset', ['user_id' => $user->id]);

        $this->info('Double authentification retiree. Tous les appareils sont deconnectes.');

        return self::SUCCESS;
    }
}
