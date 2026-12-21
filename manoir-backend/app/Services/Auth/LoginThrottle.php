<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Anti brute force sur les secrets saisis (mot de passe, code 2FA).
 *
 * Complete le rate limiting par minute. Le blocage s'allonge si les echecs
 * continuent (15 min, puis 1 h).
 *
 * Le formulaire de connexion est ouvert a tous (`$openToAnyone`) : les echecs y
 * sont comptes par compte ET par adresse, pour qu'un tiers ne bloque que
 * lui-meme. Un plafond par compte, bien plus haut, arrete une attaque menee
 * depuis de nombreuses adresses. Les autres verifications ne sont accessibles
 * qu'apres le mot de passe : le compte y est bloque quelle que soit l'adresse.
 */
class LoginThrottle
{
    private const MAX_FAILURES_PER_ACCOUNT = 5;

    private const MAX_FAILURES_PER_IP = 20;

    /** Toutes adresses confondues, en une heure. */
    private const MAX_FAILURES_FROM_EVERYWHERE = 100;

    private const LOCK_SECONDS = 15 * 60;

    private const EXTENDED_LOCK_SECONDS = 60 * 60;

    public function __construct(private readonly SecurityLogger $securityLogger) {}

    /**
     * Secondes restantes avant de pouvoir reessayer, ou 0 si autorise.
     */
    public function lockedFor(string $identifier, Request $request, bool $openToAnyone = false): int
    {
        $limits = [
            $this->ipKey($request) => [self::MAX_FAILURES_PER_IP, self::LOCK_SECONDS],
            ...$this->accountLimits($identifier, $request, $openToAnyone),
        ];

        foreach ($limits as $key => [$max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return RateLimiter::availableIn($key);
            }
        }

        return 0;
    }

    public function recordFailure(string $identifier, Request $request, bool $openToAnyone = false): void
    {
        RateLimiter::hit($this->ipKey($request), self::LOCK_SECONDS);

        foreach ($this->accountLimits($identifier, $request, $openToAnyone) as $key => [$max, $seconds]) {
            if (RateLimiter::hit($key, $seconds) === $max) {
                $this->securityLogger->warning('auth.account_temporarily_locked', ['email' => $identifier]);
            }
        }
    }

    public function clear(string $identifier, Request $request, bool $openToAnyone = false): void
    {
        foreach (array_keys($this->accountLimits($identifier, $request, $openToAnyone)) as $key) {
            RateLimiter::clear($key);
        }
    }

    /**
     * @return array<string, array{int, int}> echecs autorises et duree du blocage, par cle
     */
    private function accountLimits(string $identifier, Request $request, bool $openToAnyone): array
    {
        $account = sha1(strtolower(trim($identifier)));
        $scope = $openToAnyone ? $account.':'.$this->address($request) : $account;

        return [
            'auth-fail-account:'.$scope => [self::MAX_FAILURES_PER_ACCOUNT, self::LOCK_SECONDS],
            'auth-fail-long:'.$scope => [self::MAX_FAILURES_PER_ACCOUNT * 3, self::EXTENDED_LOCK_SECONDS],
            ...($openToAnyone
                ? ['auth-fail-total:'.$account => [self::MAX_FAILURES_FROM_EVERYWHERE, self::EXTENDED_LOCK_SECONDS]]
                : []),
        ];
    }

    private function ipKey(Request $request): string
    {
        return 'auth-fail-ip:'.$this->address($request);
    }

    /**
     * Une connexion IPv6 dispose de milliards d'adresses : seul son prefixe /64
     * la designe.
     */
    private function address(Request $request): string
    {
        $ip = (string) $request->ip();
        $binary = @inet_pton($ip);

        return $binary !== false && strlen($binary) === 16 ? bin2hex(substr($binary, 0, 8)) : $ip;
    }
}
