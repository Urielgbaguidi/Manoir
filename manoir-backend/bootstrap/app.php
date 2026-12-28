<?php

use App\Http\Middleware\AddContentSecurityPolicy;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\AnnounceContentLength;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureProfileIsComplete;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\EnsureTrustedOrigin;
use App\Http\Middleware\RefreshCalendarIfStale;
use App\Http\Middleware\RequireRecentAuthentication;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyApiCsrfToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Une API ne redirige pas vers une page de connexion : sans cela,
        // Laravel cherche une route nommee `login` qui n'existe pas et renvoie
        // 500 au lieu de 401.
        $middleware->redirectGuestsTo(fn () => null);

        $middleware->api(prepend: [AnnounceContentLength::class, SecurityHeaders::class]);
        $middleware->web(append: [AddContentSecurityPolicy::class]);

        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'super.admin' => EnsureSuperAdmin::class,
            'email.verified' => EnsureEmailIsVerified::class,
            'profile.complete' => EnsureProfileIsComplete::class,
            'calendar.fresh' => RefreshCalendarIfStale::class,
            'csrf.api' => VerifyApiCsrfToken::class,
            'trusted.origin' => EnsureTrustedOrigin::class,
            'reauth' => RequireRecentAuthentication::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Limite de frequence atteinte : dire quand reessayer, en francais.
        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $minutes = max(1, (int) ceil(((int) ($exception->getHeaders()['Retry-After'] ?? 60)) / 60));
            $delay = match (true) {
                $minutes === 1 => 'une minute',
                $minutes < 60 => "{$minutes} minutes",
                $minutes === 60 => 'une heure',
                default => ceil($minutes / 60).' heures',
            };

            return response()->json(
                ['message' => "Vous avez fait trop d'essais. Réessayez dans {$delay}."],
                429,
                $exception->getHeaders()
            );
        });

        // Jamais de jeton, mot de passe ou code dans les rapports d'erreur.
        $exceptions->dontFlash([
            'password',
            'password_confirmation',
            'current_password',
            'credential',
            'code',
            'recovery_code',
            'challenge_token',
        ]);
    })->create();
