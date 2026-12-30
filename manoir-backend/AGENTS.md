<laravel-boost-guidelines>
=== .ai/app.actions rules ===

# App/Actions guidelines

- L'application utilise le pattern Action : la logique métier vit dans des classes Action réutilisables et composables.
- Une Action peut être appelée de partout : requête HTTP, commande planifiée, job, webhook d'un prestataire, outil MCP. Elle ne touche donc jamais à la couche HTTP : pas de `Request`, pas de `response()`, pas de code HTTP, pas d'`abort()`.
- Les Actions vivent dans `app/Actions`, rangées par domaine (`app/Actions/Reservations`, `app/Actions/StayExtensions`). Leur nom dit ce qu'elles font, sans suffixe : `CancelReservation`, `ApproveStayExtension`.
- Créer une Action avec `php artisan make:class "Actions/Reservations/CancelReservation" --no-interaction`.
- Le fichier commence par `declare(strict_types=1);`, et la classe est `final readonly`. Elle a une seule méthode publique `handle()`, avec des paramètres typés (modèles, valeurs simples) et un retour typé.
- Les dépendances sont injectées par le constructeur, en propriétés `private`. Certaines Actions n'en ont pas besoin et n'ont que `handle()`. Une Action peut en appeler une autre plutôt que de dupliquer sa logique.
- Une opération qui touche plusieurs modèles s'enveloppe dans `DB::transaction(…, attempts: 3)` dans l'Action. Mails, notifications et agenda Google partent après la transaction, jamais dedans.
- Les transactions et les verrous qui protègent une écriture vivent dans l'Action, jamais dans un middleware ni dans un contrôleur : cela mettrait des règles de base de données dans la couche HTTP et garderait la transaction ouverte pendant toute la requête.
- Quand une requête concurrente peut passer la même vérification avant l'écriture (le dernier appartement libre, un paiement confirmé au même moment), l'Action verrouille la ligne parente (l'appartement, la catégorie ou la réservation) dans une transaction courte. Elle revérifie la condition sous le verrou, et n'écrit pas si elle ne tient plus.
- Ce n'est pas de la validation : l'Action ne lève jamais de `ValidationException` ni d'exception HTTP, et la requête garde sa propre vérification et son propre message.
- Une condition qui peut changer entre la requête et le verrou est revérifiée dans l'Action. Exemple : le motif est obligatoire pour annuler un séjour payé, mais un paiement peut être confirmé juste après la vérification de la requête. Le contrôleur traduit alors l'exception en erreur sur le champ `reason`.
- Quand l'appelant doit prévenir l'utilisateur, l'Action fait `throw new` d'une exception dédiée, jamais `throw_if()`. Cette exception :
  - vit dans `app/Exceptions` ;
  - est nommée d'après la règle qu'elle protège, sans suffixe `Exception` (`PaymentMustSettleFirst`, `ApartmentMustBeFree`) ;
  - a pour message par défaut le texte français montré au client ;
  - peut porter des données utiles au site en propriétés `readonly` (`existing_reservation_id`, `alternatives`).
- L'appelant attrape l'exception et choisit la réponse : le contrôleur répond `['message' => …]` avec le code HTTP qui convient, et une commande l'écrit dans son rapport.
- Quand l'erreur de la requête suffit, l'Action n'écrit simplement pas, sans rien lever.
- L'expiration des délais et la clôture des séjours terminés, déclenchées par le temps, restent dans les modèles (`markExpired()`, `completeFinishedStays()`). Les changements d'état d'un paiement restent dans `PaymentService`.

<!-- Example action class -->
```php
<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Exceptions\DemandMustBeOpen;
use App\Exceptions\PaymentMustSettleFirst;
use App\Models\Reservation;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Support\Facades\DB;

final readonly class RejectReservation
{
    public function __construct(private RequestMailer $mailer)
    {
        //
    }

    public function handle(Reservation $reservation, string $reason): Reservation
    {
        DB::transaction(function () use ($reservation, $reason): void {
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['EN_ATTENTE', 'VALIDEE_PAIEMENT_REQUIS', 'PAIEMENT_EN_COURS'], true)) {
                throw new DemandMustBeOpen;
            }

            $hasPaymentInProgress = $locked->payments()
                ->whereIn('status', ['pending', 'success'])
                ->where('created_at', '>', now()->subMinutes(30))
                ->exists();

            if ($hasPaymentInProgress || $locked->isPaymentBeingConfirmed()) {
                throw new PaymentMustSettleFirst;
            }

            $locked->update(['status' => 'REFUSEE', 'admin_notes' => $reason]);
        }, attempts: 3);

        $rejected = $reservation->fresh(['room', 'user', 'payments']);

        $this->mailer->reservationRejected($rejected);

        ReservationNotificationService::sendOnce(
            $rejected,
            'reservation_rejected',
            "Votre demande de réservation #{$rejected->id} a été refusée. Motif : {$reason}."
        );

        return $rejected;
    }
}
```

=== .ai/app.services rules ===

# App/Services guidelines

- Chaque service tiers que l'application joint par le réseau (prestataire de paiement, Google Agenda, connexion Google) est derrière un contrat : changer de fournisseur ne change qu'une classe.
- Le contrat est une interface dans `app/Contracts/Services`. Il porte le nom du rôle qu'il joue, jamais celui du fournisseur : `PaymentProvider`, `CalendarProvider`.
- Chaque implémentation vit dans `app/Services/{Rôle}s/`. Son nom est le fournisseur suivi du rôle : `app/Services/PaymentProviders/FeexPayPaymentProvider.php`, `app/Services/CalendarProviders/GoogleCalendarProvider.php`.
- Ajouter le contrat aux deux tableaux d'`AppServiceProvider` :
  - `PRODUCTION_SERVICES`, avec l'implémentation réelle ;
  - `TESTING_SERVICES`, avec une implémentation qui n'a besoin d'aucun compte, d'aucune clé ni du réseau. Elle s'appelle `Local{Rôle}` quand elle fait quand même le travail autrement (`LocalPaymentProvider` accepte le paiement sans prestataire), et `Null{Rôle}` quand elle ne répond rien (`NullCalendarProvider` ne voit aucune occupation).
- Seul l'environnement `testing` (tests automatiques) lie `TESTING_SERVICES`. Tous les autres, `local` compris, lient `PRODUCTION_SERVICES` : on doit pouvoir essayer les vrais services sur son poste avant la production. Un contrat absent de l'un des deux tableaux n'a pas de liaison dans cet environnement.
- Sur un poste `local`, le `.env` contient les clés de test (sandbox) des prestataires de paiement, jamais les clés réelles. `GOOGLE_CALENDAR_WRITE=false` permet de lire les agendas sans y écrire.
- Paiement : plusieurs prestataires coexistent, car un paiement garde celui qui l'a ouvert. Le registre des prestataires est lié comme un contrat. Hors des tests, il regroupe les implémentations réelles et choisit avec `config('payments.provider')`. Dans les tests, il ne contient que `LocalPaymentProvider`.
- Tout le reste dépend du contrat, jamais de l'implémentation : l'injecter dans les constructeurs, les méthodes de contrôleur et le `authorize()` des Form Requests, ou faire `resolve(PaymentProvider::class)` là où rien ne s'injecte.
- Le contrat parle la langue du Manoir, jamais celle du fournisseur : il expose les méthodes et les formes dont la fonctionnalité a besoin (`openTransaction()`, `verifyTransaction()`, `occupations()`), avec un `@phpstan-type` pour toute forme qu'il renvoie. URLs, charges utiles et clés du fournisseur restent dans l'implémentation.
- Une implémentation lit ses clés dans sa configuration (`config/feexpay.php`, `config/services.php`), seulement là où elle les utilise, et affirme leur type à cet endroit : `$secret = config('feexpay.secret'); assert(is_string($secret));`.
- La production et les postes `local` ont leurs clés, et `testing` lie l'implémentation locale. Rien ne vérifie donc qu'un service est configuré : pas de `isConfigured()`, `isAvailable()` ni `estActif()`, et aucune lecture de la configuration d'un service en dehors de son implémentation. Aucune clé secrète n'est envoyée au navigateur.
- Quand le Manoir est bâti autour d'un fournisseur qu'il ne pourrait pas changer, comme la connexion Google :
  - le contrat porte le nom du fournisseur avec le suffixe `Provider` (`GoogleProvider`) ;
  - l'implémentation réelle s'appelle `HttpGoogleProvider`, et la locale `NullGoogleProvider`, qui ne sait rien et répond vide ;
  - ses méthodes peuvent employer le vocabulaire du fournisseur, sans jamais exposer une requête brute.
- Seul le test unitaire de l'implémentation réelle simule le HTTP : il la crée lui-même et appelle `Http::fake()`.
- Tous les autres tests tournent avec l'implémentation locale. Ils simulent le contrat quand ils ont besoin de réponses précises (un paiement refusé, un agenda occupé).
- Ne jamais tester quelle implémentation un environnement lie (pas de `detectEnvironment()` ni de réenregistrement d'`AppServiceProvider`) : la branche production des liaisons est exclue de la couverture.
- Les classes de `app/Services` qui ne font que lire ou calculer ne parlent à personne. Elles restent des classes simples, sans contrat : `IcalParser`, `FrenchAmountInWords`, `TotpService`, `StayVoucherPdf`. Les mails passent par le mailer de Laravel, déjà interchangeable par configuration (`MAIL_MAILER=log` en local) : pas de contrat en plus.

<!-- Example service contract and implementation -->
```php
<?php

declare(strict_types=1);

namespace App\Contracts\Services;

use App\Models\Room;

interface CalendarProvider
{
    /**
     * @return list<array{check_in: string, check_out: string}>
     */
    public function occupations(Room $room, string $from, string $to): array;
}

namespace App\Services\CalendarProviders;

use App\Contracts\Services\CalendarProvider;

final readonly class GoogleCalendarProvider implements CalendarProvider
{
    // ...
}
```

=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== laravel/v13 rules ===

# Laravel 13

- Use `search-docs` for version-specific Laravel documentation and code examples before changes that depend on Laravel APIs or behavior.
- This project uses the streamlined Laravel 11+ structure: register middleware, exceptions, and routing in `bootstrap/app.php` and service providers in `bootstrap/providers.php`. There is no `app/Http/Kernel.php` or `app/Console/Kernel.php`, and commands in `app/Console/Commands/` auto-register.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.

- Laravel allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
