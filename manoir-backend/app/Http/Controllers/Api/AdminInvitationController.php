<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminInvitation;
use App\Models\User;
use App\Services\Auth\AuthCookies;
use App\Services\Auth\AuthSessionManager;
use App\Services\Auth\SecurityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * Acceptation d'une invitation d'administrateur (lien recu par mail) : la
 * personne choisit son mot de passe, son compte administrateur est cree et
 * sa session s'ouvre.
 */
class AdminInvitationController extends Controller
{
    private const INVALID = 'Cette invitation est invalide ou a expiré. Demandez-en une nouvelle au super administrateur.';

    public function __construct(
        private readonly AuthSessionManager $sessions,
        private readonly AuthCookies $cookies,
        private readonly SecurityLogger $securityLogger,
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
            return response()->json(['message' => self::INVALID], 404);
        }

        return response()->json([
            'email' => $invitation->email,
            'first_name' => $invitation->first_name,
            'last_name' => $invitation->last_name,
            'expires_at' => $invitation->expires_at->toIso8601String(),
        ]);
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);

        $invitation = AdminInvitation::findValid($data['email'], $data['token']);

        if (! $invitation) {
            return response()->json(['message' => self::INVALID], 404);
        }

        if (User::where('email', $invitation->email)->exists()) {
            $invitation->delete();

            return response()->json(['message' => 'Un compte existe déjà avec cette adresse. Connectez-vous.'], 409);
        }

        $user = DB::transaction(function () use ($invitation, $data) {
            $user = User::create([
                'name' => $invitation->fullName(),
                'email' => $invitation->email,
                'password' => Hash::make($data['password']),
            ]);
            // L'adresse est prouvee par le lien du mail.
            $user->forceFill(['is_admin' => true, 'email_verified_at' => now()])->save();
            $invitation->delete();

            return $user;
        });

        $this->securityLogger->info('admin.invitation_accepted', ['user_id' => $user->id]);

        $tokens = $this->sessions->start($user->fresh(), $request);

        return $this->cookies->attach(response()->json([
            'message' => 'Bienvenue dans l\'équipe d\'administration !',
            'user' => $user->fresh(),
            'csrf_token' => $tokens->csrfToken,
        ], 201), $tokens);
    }
}
