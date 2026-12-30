<?php

namespace App\Providers;

use App\Contracts\Services\CalendarProvider;
use App\Contracts\Services\GoogleProvider;
use App\Contracts\Services\PaymentProviders;
use App\Contracts\Services\PaymentRelay;
use App\Contracts\Services\WhatsAppMessenger;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\Auth\JwtRequestAuthenticator;
use App\Services\CalendarProviders\GoogleCalendarProvider;
use App\Services\CalendarProviders\NullCalendarProvider;
use App\Services\GoogleProviders\HttpGoogleProvider;
use App\Services\GoogleProviders\NullGoogleProvider;
use App\Services\PaymentProviders\LocalPaymentProviders;
use App\Services\PaymentProviders\ProductionPaymentProviders;
use App\Services\PaymentRelays\FeexPayPaymentRelay;
use App\Services\PaymentRelays\NullPaymentRelay;
use App\Services\WhatsAppMessengers\MetaWhatsAppMessenger;
use App\Services\WhatsAppMessengers\NullWhatsAppMessenger;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Services tiers, joints par le reseau.
     *
     * @var array<class-string, class-string>
     */
    private const PRODUCTION_SERVICES = [
        CalendarProvider::class => GoogleCalendarProvider::class,
        GoogleProvider::class => HttpGoogleProvider::class,
        PaymentProviders::class => ProductionPaymentProviders::class,
        PaymentRelay::class => FeexPayPaymentRelay::class,
        WhatsAppMessenger::class => MetaWhatsAppMessenger::class,
    ];

    /**
     * Les memes, sans compte, sans cle et sans reseau : tests automatiques
     * seulement. Un poste de developpement (`local`) utilise les vrais, avec les
     * cles de test (sandbox) de son .env.
     *
     * @var array<class-string, class-string>
     */
    private const TESTING_SERVICES = [
        CalendarProvider::class => NullCalendarProvider::class,
        GoogleProvider::class => NullGoogleProvider::class,
        PaymentProviders::class => LocalPaymentProviders::class,
        PaymentRelay::class => NullPaymentRelay::class,
        WhatsAppMessenger::class => NullWhatsAppMessenger::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $services = self::TESTING_SERVICES;

        // @codeCoverageIgnoreStart
        if (! $this->app->environment('testing')) {
            $services = self::PRODUCTION_SERVICES;
        }
        // @codeCoverageIgnoreEnd

        foreach ($services as $contract => $implementation) {
            $this->app->bind($contract, $implementation);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureAuthentication();
        $this->configureRateLimiting();
        $this->configurePasswordRules();
        $this->configureUrls();

        Gate::policy(User::class, UserPolicy::class);
    }

    /**
     * Regle commune a tout nouveau mot de passe (inscription, reinitialisation,
     * changement, invitation admin) : 8 caracteres, lettres et chiffres, et
     * absent des fuites de donnees connues (Have I Been Pwned). Seuls les 5
     * premiers caracteres de l'empreinte SHA-1 quittent le serveur
     * (k-anonymat) : le mot de passe lui-meme n'est jamais transmis. Si le
     * service est injoignable, le mot de passe est accepte.
     */
    private function configurePasswordRules(): void
    {
        Password::defaults(fn (): Password => Password::min(8)->letters()->numbers()->uncompromised());
    }

    /**
     * Les liens generes (facture et confirmation d'adresse dans les mails)
     * partent toujours de APP_URL. Par defaut, Laravel reprend l'adresse de la
     * requete en cours : un mail envoye pendant un webhook recu par ngrok
     * contenait donc un lien ngrok.
     */
    private function configureUrls(): void
    {
        $root = rtrim((string) config('app.url'), '/');

        URL::forceRootUrl($root);
        URL::forceScheme((string) (parse_url($root, PHP_URL_SCHEME) ?: 'https'));
    }

    /**
     * Guard `jwt` : chaque requete protegee revalide le jeton ET la session.
     */
    private function configureAuthentication(): void
    {
        Auth::viaRequest('jwt', fn (Request $request) => app(JwtRequestAuthenticator::class)($request));
    }

    /**
     * Limiteurs nommes.
     *
     * Attention : un `throttle:6,1` anonyme est keye sur (domaine, IP) et
     * ignore l'URL. Toutes les routes qui l'utilisent partagent donc le meme
     * compteur, et se connecter epuise le quota de la confirmation d'email.
     * Chaque limiteur nomme dispose au contraire de son propre compteur.
     */
    private function configureRateLimiting(): void
    {
        // Connexion : keye sur l'IP ET l'email vise, pour qu'une attaque sur
        // un compte ne bloque pas les autres utilisateurs derriere la meme IP.
        // Le blocage apres echecs repetes est gere par LoginThrottle.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(6)->by($request->ip().'|'.strtolower((string) $request->input('email'))),
            Limit::perMinute(30)->by($request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perHour(20)->by($request->ip()),
        ]);

        RateLimiter::for('google-auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Un navigateur rafraichit au plus toutes les quelques minutes par
        // onglet : au-dela, c'est un script.
        RateLimiter::for('auth-refresh', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip()),
            Limit::perHour(10)->by(strtolower((string) $request->input('email')).'|'.$request->ip()),
        ]);

        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(6)->by(
            $request->user()?->id ?: $request->ip()
        ));

        RateLimiter::for('reauthenticate', fn (Request $request) => Limit::perMinute(6)->by(
            $request->user()?->id ?: $request->ip()
        ));

        RateLimiter::for('phone-submit', fn (Request $request) => Limit::perMinute(5)->by(
            $request->user()?->id ?: $request->ip()
        ));

        // Ouverture du lien de confirmation. Le nombre d'essais par lien est
        // deja plafonne dans EmailVerificationCode ; cette limite-ci protege en
        // plus contre un attaquant qui essaierait des adresses en boucle.
        RateLimiter::for('email-verify', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
            Limit::perMinute(5)->by(strtolower((string) $request->input('email'))),
        ]);

        // Declencheur de synchronisation appele de l'exterieur : quelques appels
        // par heure suffisent, et cela borne la charge sur l'API Google.
        RateLimiter::for('calendar-sync', fn (Request $request) => Limit::perMinute(6)->by($request->ip()));

        // Chaque renvoi consomme le quota d'envoi : on serre volontairement.
        RateLimiter::for('email-resend', fn (Request $request) => [
            Limit::perHour(3)->by(strtolower((string) $request->input('email'))),
            Limit::perHour(10)->by($request->ip()),
        ]);

        RateLimiter::for('payments', fn (Request $request) => Limit::perMinute(10)->by(
            $request->user()?->id ?: $request->ip()
        ));

        // Demandes de reservation et de prolongation : chacune previent
        // l'equipe par mail. Seules les demandes creees comptent : un client qui
        // corrige ses dates n'est pas penalise. Les essais refuses ont leur
        // propre plafond, plus large.
        RateLimiter::for('stay-requests', function (Request $request) {
            $client = $request->user()?->id ?: $request->ip();
            $created = fn (Response $response): bool => $response->getStatusCode() === Response::HTTP_CREATED;

            return [
                Limit::perMinute(20)->by("essais:{$client}"),
                Limit::perMinute(5)->by("minute:{$client}")->after($created),
                Limit::perDay(20)->by("jour:{$client}")->after($created),
            ];
        });

        // Modification ou annulation d'une demande.
        RateLimiter::for('stay-changes', fn (Request $request) => Limit::perMinute(10)->by(
            $request->user()?->id ?: $request->ip()
        ));

        // Chaque PDF est fabrique a la demande : couteux pour le serveur.
        RateLimiter::for('documents', fn (Request $request) => Limit::perMinute(20)->by(
            $request->user()?->id ?: $request->ip()
        ));

        // Ouverte aux visiteurs : une meme IP (reseau mobile, Wi-Fi d'hotel)
        // peut cacher beaucoup de monde, d'ou une limite plus large.
        RateLimiter::for('availability', function (Request $request) {
            $user = $request->user();

            return $user
                ? Limit::perMinute(60)->by("client:{$user->id}")
                : Limit::perMinute(300)->by("ip:{$request->ip()}");
        });

        // Avis : quelques envois ou corrections suffisent.
        RateLimiter::for('reviews', fn (Request $request) => Limit::perMinute(5)->by(
            $request->user()?->id ?: $request->ip()
        ));

        // Suivi d'un paiement en cours (une verification toutes les ~4 s).
        RateLimiter::for('payment-status', fn (Request $request) => Limit::perMinute(30)->by(
            $request->user()?->id ?: $request->ip()
        ));

        // Suivi fait par la fenetre FeexPay elle-meme (toutes les 5 a 15 s) :
        // compte a part, pour ne pas bloquer celui du site.
        RateLimiter::for('feexpay-status', fn (Request $request) => Limit::perMinute(30)->by(
            $request->user()?->id ?: $request->ip()
        ));
    }
}
