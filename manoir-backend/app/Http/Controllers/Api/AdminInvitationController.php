<?php

namespace App\Http\Controllers\Api;

use App\Actions\Administrators\AcceptAdminInvitation;
use App\Exceptions\AccountMustNotExist;
use App\Exceptions\InvitationMustBeValid;
use App\Http\Controllers\Controller;
use App\Models\AdminInvitation;
use App\Services\Auth\AuthCookies;
use App\Services\Auth\AuthSessionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

/**
 * Acceptation d'une invitation d'administrateur (lien recu par mail) : la
 * personne choisit son mot de passe, son compte administrateur est cree et
 * sa session s'ouvre.
 */
class AdminInvitationController extends Controller
{
    public function __construct(
        private readonly AuthSessionManager $sessions,
        private readonly AuthCookies $cookies,
    ) {}

    /**
     * Informations affichees sur la page d'acceptation.
     */
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
        ]);

        $invitation = AdminInvitation::findValid($data['email'], $data['token']);

        if (! $invitation) {
            return $this->refusal(new InvitationMustBeValid, 404);
        }

        return response()->json([
            'email' => $invitation->email,
            'first_name' => $invitation->first_name,
            'last_name' => $invitation->last_name,
            'expires_at' => $invitation->expires_at->toIso8601String(),
        ]);
    }

    public function accept(Request $request, AcceptAdminInvitation $acceptAdminInvitation): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::defaults()],
        ]);

        $invitation = AdminInvitation::findValid($data['email'], $data['token']);

        if (! $invitation) {
            return $this->refusal(new InvitationMustBeValid, 404);
        }

        try {
            $user = $acceptAdminInvitation->handle($invitation, $data['password']);
        } catch (InvitationMustBeValid $refusal) {
            return $this->refusal($refusal, 404);
        } catch (AccountMustNotExist $refusal) {
            return $this->refusal($refusal, 409);
        }

        $tokens = $this->sessions->start($user->fresh(), $request);

        return $this->cookies->attach(response()->json([
            'message' => 'Bienvenue dans l\'équipe d\'administration !',
            'user' => $user->fresh(),
            'csrf_token' => $tokens->csrfToken,
        ], 201), $tokens);
    }
}
