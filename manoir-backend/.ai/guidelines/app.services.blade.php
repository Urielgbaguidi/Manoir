# App/Services guidelines

- Chaque service tiers que l'application joint par le réseau (prestataire de paiement, Google Agenda, connexion Google) est derrière un contrat : changer de fournisseur ne change qu'une classe.
- Le contrat est une interface dans `app/Contracts/Services`. Il porte le nom du rôle qu'il joue, jamais celui du fournisseur : `PaymentProvider`, `CalendarProvider`.
- Chaque implémentation vit dans `app/Services/{Rôle}s/`. Son nom est le fournisseur suivi du rôle : `app/Services/PaymentProviders/FeexPayPaymentProvider.php`, `app/Services/CalendarProviders/GoogleCalendarProvider.php`.
- Ajouter le contrat aux deux tableaux d'`AppServiceProvider` :
  - `PRODUCTION_SERVICES`, avec l'implémentation réelle ;
  - `LOCAL_SERVICES`, avec une implémentation qui n'a besoin d'aucun compte, d'aucune clé ni du réseau. Elle s'appelle `Local{Rôle}` quand elle fait quand même le travail autrement (`LocalPaymentProvider` accepte le paiement sans prestataire), et `Null{Rôle}` quand elle ne répond rien (`NullCalendarProvider` ne voit aucune occupation).
- Les environnements `local` et `testing` lient seulement `LOCAL_SERVICES`, tous les autres seulement `PRODUCTION_SERVICES` : un contrat absent de l'un des deux tableaux n'a pas de liaison dans cet environnement. Pour essayer un vrai prestataire en sandbox depuis son poste, lancer l'application avec `APP_ENV=staging`.
- Paiement : plusieurs prestataires coexistent, car un paiement garde celui qui l'a ouvert. Le registre des prestataires est lié comme un contrat. En production, il regroupe les implémentations réelles et choisit avec `config('payments.provider')`. En local, il ne contient que `LocalPaymentProvider`.
- Tout le reste dépend du contrat, jamais de l'implémentation : l'injecter dans les constructeurs, les méthodes de contrôleur et le `authorize()` des Form Requests, ou faire `resolve(PaymentProvider::class)` là où rien ne s'injecte.
- Le contrat parle la langue du Manoir, jamais celle du fournisseur : il expose les méthodes et les formes dont la fonctionnalité a besoin (`openTransaction()`, `verifyTransaction()`, `occupations()`), avec un `@phpstan-type` pour toute forme qu'il renvoie. URLs, charges utiles et clés du fournisseur restent dans l'implémentation.
- Une implémentation lit ses clés dans sa configuration (`config/feexpay.php`, `config/services.php`), seulement là où elle les utilise, et affirme leur type à cet endroit : `$secret = config('feexpay.secret'); assert(is_string($secret));`.
- La production a toujours ses clés, et `local` et `testing` lient l'implémentation locale. Rien ne vérifie donc qu'un service est configuré : pas de `isConfigured()`, `isAvailable()` ni `estActif()`, et aucune lecture de la configuration d'un service en dehors de son implémentation. Aucune clé secrète n'est envoyée au navigateur.
- Quand le Manoir est bâti autour d'un fournisseur qu'il ne pourrait pas changer, comme la connexion Google :
  - le contrat porte le nom du fournisseur avec le suffixe `Provider` (`GoogleProvider`) ;
  - l'implémentation réelle s'appelle `HttpGoogleProvider`, et la locale `NullGoogleProvider`, qui ne sait rien et répond vide ;
  - ses méthodes peuvent employer le vocabulaire du fournisseur, sans jamais exposer une requête brute.
- Seul le test unitaire de l'implémentation réelle simule le HTTP : il la crée lui-même et appelle `Http::fake()`.
- Tous les autres tests tournent avec l'implémentation locale. Ils simulent le contrat quand ils ont besoin de réponses précises (un paiement refusé, un agenda occupé).
- Ne jamais tester quelle implémentation un environnement lie (pas de `detectEnvironment()` ni de réenregistrement d'`AppServiceProvider`) : la branche production des liaisons est exclue de la couverture.
- Les classes de `app/Services` qui ne font que lire ou calculer ne parlent à personne. Elles restent des classes simples, sans contrat : `IcalParser`, `FrenchAmountInWords`, `TotpService`, `StayVoucherPdf`. Les mails passent par le mailer de Laravel, déjà interchangeable par configuration (`MAIL_MAILER=log` en local) : pas de contrat en plus.

@boostsnippet('Example service contract and implementation', 'php')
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
@endboostsnippet
