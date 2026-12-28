<?php

use App\Http\Controllers\Api\AccountSecurityController;
use App\Http\Controllers\Api\Admin\AdministratorController;
use App\Http\Controllers\Api\Admin\AdminPaymentController;
use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Api\Admin\AdminReservationReportController;
use App\Http\Controllers\Api\Admin\AdminReviewController;
use App\Http\Controllers\Api\Admin\AdminRoomCategoryController;
use App\Http\Controllers\Api\Admin\AdminRoomController;
use App\Http\Controllers\Api\Admin\AdminStatsController;
use App\Http\Controllers\Api\Admin\AdminStayExtensionController;
use App\Http\Controllers\Api\Admin\AdminUserController;
use App\Http\Controllers\Api\Admin\AdminVoucherController;
use App\Http\Controllers\Api\AdminInvitationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CalendarSyncController;
use App\Http\Controllers\Api\FedaPayWebhookController;
use App\Http\Controllers\Api\FeexPayRelayController;
use App\Http\Controllers\Api\FeexPayWebhookController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\KkiapayWebhookController;
use App\Http\Controllers\Api\MonerooWebhookController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ReservationController;
use App\Http\Controllers\Api\ReservationInvoicePdfController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\RoomCategoryController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\StayExtensionController;
use App\Http\Controllers\Api\StayVoucherController;
use App\Services\Payments\FeexPayRelay;
use Illuminate\Support\Facades\Route;
use WendellAdriel\Idempotency\Http\Middleware\Idempotent;

/*
|--------------------------------------------------------------------------
| Principe : tout est PRIVE par defaut.
|--------------------------------------------------------------------------
|
| Seules les routes de la section « Routes publiques » ci-dessous sont
| accessibles sans session. Toute nouvelle route doit etre ajoutee dans un
| groupe protege, sauf decision explicite.
|
| Idempotence (wendelladriel/laravel-idempotency) : les routes qui creent une
| demande ou un paiement exigent l'en-tete Idempotency-Key. Les reponses en
| erreur ne sont pas memorisees, pour qu'un nouvel essai avec la meme cle
| soit reexecute.
|
*/

$idempotent = Idempotent::using(
    required: true,
    cacheStatuses: ['client_error' => false, 'server_error' => false],
);

/*
|--------------------------------------------------------------------------
| Routes publiques
|--------------------------------------------------------------------------
*/

// Les POST publics d'authentification verifient l'origine : un formulaire
// inter-site ne doit pas pouvoir ouvrir une session a l'insu de la victime.
// Le middleware ignore les clients sans en-tete Origin (CLI, tests, mobile).
Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware(['throttle:register', 'trusted.origin']);
    Route::post('/email/verify', [AuthController::class, 'verifyEmail'])->middleware(['throttle:email-verify', 'trusted.origin']);
    Route::post('/email/resend', [AuthController::class, 'resendVerification'])->middleware(['throttle:email-resend', 'trusted.origin']);
    Route::post('/login', [AuthController::class, 'login'])->middleware(['throttle:login', 'trusted.origin']);
    Route::post('/two-factor/challenge', [AuthController::class, 'twoFactorChallenge'])->middleware(['throttle:two-factor', 'trusted.origin']);
    Route::post('/google', [AuthController::class, 'google'])->middleware(['throttle:google-auth', 'trusted.origin']);

    // Invitation d'administrateur (lien recu par mail).
    Route::get('/invitations', [AdminInvitationController::class, 'show'])->middleware('throttle:email-verify');
    Route::post('/invitations/accept', [AdminInvitationController::class, 'accept'])->middleware(['throttle:email-verify', 'trusted.origin']);

    // S'appuient sur le seul cookie de refresh : l'origine est controlee.
    Route::post('/refresh', [AuthController::class, 'refresh'])->middleware(['throttle:auth-refresh', 'trusted.origin']);
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('trusted.origin');

    // Etat de session : user: null pour un visiteur (pas de 401).
    Route::get('/session', [AuthController::class, 'session']);

    Route::middleware(['throttle:password-reset', 'trusted.origin'])->group(function () {
        Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink']);
        Route::post('/reset-password', [PasswordResetController::class, 'reset']);
    });
});

// Catalogue. `calendar.fresh` relit Google Agenda avant de repondre ; le nombre
// est l'age maximal, en secondes, d'une lecture deja faite. Les pages vues par
// tous (`differe`) s'affichent sans attendre : l'agenda est relu juste apres.
Route::middleware('calendar.fresh')->group(function () {
    Route::get('/rooms/{slug}', [RoomController::class, 'show']);
});

Route::middleware('calendar.fresh:differe')->group(function () {
    Route::get('/rooms/{slug}/reviews', [ReviewController::class, 'index']);
    Route::get('/room-categories', [RoomCategoryController::class, 'index']);
    Route::get('/room-categories/{category}', [RoomCategoryController::class, 'show']);
});

Route::middleware(['throttle:availability', 'calendar.fresh:10'])->group(function () {
    Route::post('/room-categories/{category}/check-availability', [RoomCategoryController::class, 'checkAvailability']);
});

// Bon de Sejour depuis le bouton du mail de confirmation de paiement : lien
// signe et limite dans le temps (aucune session requise, URL infalsifiable).
Route::get('/vouchers/{voucherId}/download', [StayVoucherController::class, 'signedDownload'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('vouchers.signed-download');

// Declencheur pour un cron externe. Protege par un jeton secret ; sans jeton
// configure, la route repond 404.
Route::post('/calendar/sync', [CalendarSyncController::class, 'trigger'])
    ->middleware('throttle:calendar-sync');

// Webhook Moneroo : signe par `X-Moneroo-Signature`.
Route::post('/webhooks/moneroo', MonerooWebhookController::class)
    ->name('webhooks.moneroo');

// Webhook FedaPay : meme principe, signe par `X-FEDAPAY-SIGNATURE`.
Route::post('/webhooks/fedapay', FedaPayWebhookController::class)
    ->name('webhooks.fedapay');

// Webhook KkiaPay : secret partage dans `x-kkiapay-secret`.
Route::post('/webhooks/kkiapay', KkiapayWebhookController::class)
    ->name('webhooks.kkiapay');

// Webhook FeexPay : POST serveur-a-serveur, authentifie par signature HMAC
// (`x-feexpay-signature`). Aucune session, aucun CSRF : le secret partage fait
// foi. L'URL est configuree dans le tableau de bord FeexPay.
Route::post('/webhooks/feexpay', FeexPayWebhookController::class)
    ->name('webhooks.feexpay');

/*
|--------------------------------------------------------------------------
| Session connectee, avant finalisation du profil
|--------------------------------------------------------------------------
|
| Accessible a un compte Google qui n'a pas encore saisi son telephone : il
| doit pouvoir lire sa session et completer son numero.
|
*/

Route::middleware(['auth:api', 'csrf.api'])->group(function () {
    Route::get('/user', [AuthController::class, 'me']);
    Route::post('/user/phone', [AccountSecurityController::class, 'completePhone'])
        ->middleware(['email.verified', 'throttle:phone-submit']);
});

/*
|--------------------------------------------------------------------------
| Compte : profil et securite (email confirme requis)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:api', 'csrf.api', 'email.verified'])->group(function () {
    Route::post('/auth/reauthenticate', [AccountSecurityController::class, 'reauthenticate'])
        ->middleware('throttle:reauthenticate');

    Route::get('/auth/sessions', [AccountSecurityController::class, 'listSessions']);
    Route::delete('/auth/sessions/{sessionId}', [AccountSecurityController::class, 'revokeSession']);

    Route::put('/user/profile', [AccountSecurityController::class, 'updateProfile']);

    Route::post('/auth/two-factor/confirm', [AccountSecurityController::class, 'confirmTwoFactorSetup'])
        ->middleware('throttle:two-factor');

    // Actions sensibles : reauthentification recente obligatoire.
    Route::middleware('reauth')->group(function () {
        Route::put('/user/password', [AccountSecurityController::class, 'updatePassword']);
        Route::post('/auth/sessions/revoke-others', [AccountSecurityController::class, 'revokeOtherSessions']);
        Route::post('/auth/two-factor/setup', [AccountSecurityController::class, 'beginTwoFactorSetup']);
        Route::delete('/auth/two-factor', [AccountSecurityController::class, 'disableTwoFactor']);
        Route::post('/auth/two-factor/recovery-codes', [AccountSecurityController::class, 'regenerateRecoveryCodes']);
    });
});

/*
|--------------------------------------------------------------------------
| Espace client (email confirme + telephone renseigne)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:api', 'csrf.api', 'email.verified', 'profile.complete'])->group(function () use ($idempotent) {
    // Demandes de reservation : gratuites, soumises a validation.
    Route::post('/reservations', [ReservationController::class, 'store'])->middleware(['throttle:stay-requests', $idempotent, 'calendar.fresh:0']);
    Route::get('/reservations', [ReservationController::class, 'myReservations']);
    Route::post('/reservations/vider-historique', [ReservationController::class, 'viderHistorique']);
    Route::get('/reservations/{id}', [ReservationController::class, 'show']);
    Route::get('/reservations/{id}/invoice-pdf', [ReservationInvoicePdfController::class, 'download'])->middleware('throttle:documents');
    Route::get('/reservations/{id}/payments', [ReservationController::class, 'payments']);
    Route::post('/reservations/{id}/invoice-download', [ReservationController::class, 'markInvoiceDownloaded']);
    Route::post('/reservations/{id}/cancel', [ReservationController::class, 'cancel'])->middleware('throttle:stay-changes');
    // Modification d'une demande tant qu'elle est en attente de validation.
    Route::put('/reservations/{id}', [ReservationController::class, 'update'])->middleware(['throttle:stay-changes', 'calendar.fresh:0']);
    Route::post('/reservations/{id}/masquer', [ReservationController::class, 'masquer']);

    // Avis : uniquement sur un sejour termine, modifiable ensuite.
    Route::put('/reservations/{id}/review', [ReviewController::class, 'save'])->middleware('throttle:reviews');

    // Prolongations de sejour.
    Route::get('/reservations/{id}/extensions', [StayExtensionController::class, 'index']);
    Route::post('/reservations/{id}/extensions', [StayExtensionController::class, 'store'])->middleware(['throttle:stay-requests', $idempotent, 'calendar.fresh:0']);
    // Modification de la date tant que la demande est en attente de validation.
    Route::put('/extensions/{id}', [StayExtensionController::class, 'update'])->middleware(['throttle:stay-changes', 'calendar.fresh:0']);
    Route::post('/extensions/{id}/cancel', [StayExtensionController::class, 'cancel'])->middleware('throttle:stay-changes');

    // Paiements en ligne : ouverts uniquement apres validation par l'admin.
    Route::middleware('throttle:payments')->group(function () use ($idempotent) {
        Route::post('/reservations/{id}/payments', [PaymentController::class, 'initiateForReservation'])->middleware([$idempotent, 'calendar.fresh:0']);
        Route::post('/extensions/{id}/payments', [PaymentController::class, 'initiateForExtension'])->middleware([$idempotent, 'calendar.fresh:0']);
        // Appels de la fenetre FeexPay : le serveur y ajoute la cle API.
        Route::post('/payments/{paymentId}/feexpay/{operation}', [FeexPayRelayController::class, 'send'])
            ->whereIn('operation', array_keys(FeexPayRelay::OPERATIONS));
    });
    // Verification du resultat annonce par la fenetre FeexPay, puis suivi tant
    // que le client valide sur son telephone : limite dediee.
    Route::middleware('throttle:payment-status')->group(function () {
        Route::post('/payments/{paymentId}/verify', [PaymentController::class, 'verify']);
        Route::post('/payments/{paymentId}/submission', [PaymentController::class, 'submit']);
        Route::delete('/payments/{paymentId}/submission', [PaymentController::class, 'cancelSubmission']);
    });
    Route::get('/payments/{paymentId}/feexpay/status/{reference}', [FeexPayRelayController::class, 'status'])
        ->where('reference', '[A-Za-z0-9_\-]{1,100}')
        ->middleware('throttle:feexpay-status');
    Route::get('/payments/channels', [PaymentController::class, 'channels']);
    Route::get('/payments/{paymentId}/status', [PaymentController::class, 'status']);

    // Bons de Sejour (emis apres paiement) et factures.
    Route::get('/reservations/{id}/vouchers', [StayVoucherController::class, 'index']);
    Route::get('/vouchers/{voucherId}/pdf', [StayVoucherController::class, 'download'])->middleware('throttle:documents');
    Route::get('/payments/{paymentId}/invoice', [InvoiceController::class, 'show']);

    // Notifications in-app.
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);
});

/*
|--------------------------------------------------------------------------
| Administration
|--------------------------------------------------------------------------
|
| Le role est relu en base a chaque requete (middleware `admin`) : rien de ce
| que le frontend affirme n'est pris en compte.
|
*/

Route::middleware(['auth:api', 'csrf.api', 'email.verified', 'profile.complete', 'admin'])->prefix('admin')->group(function () {
    // Demandes de reservation.
    Route::get('/reservations', [AdminReservationController::class, 'index']);
    Route::post('/reservations/report', [AdminReservationReportController::class, 'download']);
    Route::get('/occupied-rooms', [AdminReservationController::class, 'occupiedRooms']);
    Route::post('/reservations/{id}/approve', [AdminReservationController::class, 'approve'])->middleware('calendar.fresh:0');
    Route::post('/reservations/{id}/reject', [AdminReservationController::class, 'reject']);

    // Demandes de prolongation.
    Route::get('/reviews', [AdminReviewController::class, 'index']);
    Route::post('/reviews/{id}/hide', [AdminReviewController::class, 'hide']);
    Route::post('/reviews/{id}/publish', [AdminReviewController::class, 'publish']);

    Route::get('/extensions', [AdminStayExtensionController::class, 'index']);
    Route::post('/extensions/{id}/approve', [AdminStayExtensionController::class, 'approve'])->middleware('calendar.fresh:0');
    Route::post('/extensions/{id}/reject', [AdminStayExtensionController::class, 'reject']);

    // Appartements et categories.
    Route::post('/rooms/{room}/media', [AdminRoomController::class, 'uploadMedia']);
    Route::apiResource('/rooms', AdminRoomController::class);
    Route::get('/room-categories', [AdminRoomCategoryController::class, 'index']);
    Route::put('/room-categories/{category}', [AdminRoomCategoryController::class, 'update']);
    Route::post('/room-categories/{category}/media', [AdminRoomCategoryController::class, 'uploadMedia']);

    Route::get('/stats', [AdminStatsController::class, 'dashboard']);

    // Paiements et factures (Bons de Sejour) : lecture seule.
    Route::get('/payments', [AdminPaymentController::class, 'index']);
    Route::get('/vouchers', [AdminVoucherController::class, 'index']);
    Route::get('/vouchers/{id}/pdf', [AdminVoucherController::class, 'download']);

    // Utilisateurs : consultation et modification uniquement. AUCUNE route
    // de suppression (voir UserPolicy).
    Route::get('/users', [AdminUserController::class, 'index']);
    Route::put('/users/{id}', [AdminUserController::class, 'update']);
    // Nommation/demission d'un administrateur : identite confirmee recentement,
    // comme pour inviter ou retirer un administrateur.
    Route::put('/users/{id}/toggle-admin', [AdminUserController::class, 'toggleAdmin'])->middleware('reauth');

    // Equipe d'administration : super administrateur uniquement (404 sinon).
    // Les actions qui donnent ou retirent des droits exigent une identite
    // confirmee recemment.
    Route::middleware('super.admin')->prefix('administrators')->group(function () {
        Route::get('/', [AdministratorController::class, 'index']);
        Route::post('/test-mail', [AdministratorController::class, 'testMail'])->middleware('throttle:5,10');
        Route::delete('/invitations/{id}', [AdministratorController::class, 'cancelInvitation']);

        Route::middleware('reauth')->group(function () {
            Route::post('/invitations', [AdministratorController::class, 'invite'])->middleware('throttle:20,60');
            Route::post('/{id}/revoke', [AdministratorController::class, 'revoke']);
        });
    });
});
