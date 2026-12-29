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

@boostsnippet('Example action class', 'php')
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
@endboostsnippet
