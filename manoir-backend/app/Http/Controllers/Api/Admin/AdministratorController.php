<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ManoirNotificationMail;
use App\Models\AdminInvitation;
use App\Models\User;
use App\Services\Auth\SecurityLogger;
use App\Services\Notifications\RequestMailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Equipe d'administration (super administrateur uniquement, middleware
 * `super.admin`) : liste des administrateurs, invitations, promotion d'un
 * compte existant, retrait des droits et test de l'envoi des e-mails.
 */
class AdministratorController extends Controller
{
    public function __construct(
        private readonly SecurityLogger $securityLogger,
        private readonly RequestMailer $mailer,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $me = $request->user();

        $administrators = User::query()
            ->where(fn ($query) => $query->where('is_admin', true)->orWhere('is_super_admin', true))
            ->orderByDesc('is_super_admin')
            ->orderBy('created_at')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_super_admin' => (bool) $user->is_super_admin,
                'email_verified' => $user->email_verified_at !== null,
                'created_at' => $user->created_at?->toIso8601String(),
                'is_self' => $user->id === $me->id,
            ]);

        $invitations = AdminInvitation::query()
            ->pending()
            ->latest()
            ->get()
            ->map(fn (AdminInvitation $invitation) => $this->presentInvitation($invitation));

        return response()->json([
            'administrators' => $administrators,
            'invitations' => $invitations,
        ]);
    }

    /**
     * Invite une personne qui n'a pas encore de compte. Elle recoit un lien
     * (24 heures) pour choisir son mot de passe.
     */
    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'min:2', 'max:100'],
            'last_name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
        ]);
        $email = strtolower(trim($data['email']));

        if ($existing = User::where('email', $email)->first()) {
            $message = $existing->isAdmin()
                ? 'Cette personne est déjà administrateur.'
                : 'Un compte existe déjà avec cette adresse : utilisez « Promouvoir un compte existant ».';

            return response()->json(['message' => $message, 'errors' => ['email' => [$message]]], 422);
        }

        [$invitation, $token] = AdminInvitation::issue(
            $email,
            trim($data['first_name']),
            trim($data['last_name']),
            $request->user(),
        );

        $this->mailer->adminInvitation($invitation, $token, $request->user());
        $this->securityLogger->info('admin.invitation_sent', ['invitation_id' => $invitation->id, 'by' => $request->user()->id]);

        return response()->json([
            'message' => "Invitation envoyée à {$email}.",
            'invitation' => $this->presentInvitation($invitation),
        ], 201);
    }

    public function cancelInvitation(string $id): JsonResponse
    {
        AdminInvitation::findOrFail($id)->delete();

        return response()->json(['message' => 'Invitation annulée.']);
    }

    /**
     * Comptes clients pouvant etre promus (adresse confirmee).
     */
    public function candidates(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        if (mb_strlen($search) < 2) {
            return response()->json(['users' => []]);
        }

        $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        $users = User::query()
            ->where('is_admin', false)
            ->where('is_super_admin', false)
            ->whereNotNull('email_verified_at')
            ->where(fn ($query) => $query->where('name', 'like', $term)->orWhere('email', 'like', $term))
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'email', 'created_at']);

        return response()->json(['users' => $users]);
    }

    public function promote(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);

        if ($user->isAdmin()) {
            return response()->json(['message' => 'Cette personne est déjà administrateur.'], 422);
        }

        if (! $user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Ce compte n\'a pas encore confirmé son adresse e-mail.'], 422);
        }

        $user->forceFill(['is_admin' => true])->save();
        $this->mailer->adminPromoted($user);
        $this->securityLogger->info('admin.promoted', ['user_id' => $user->id, 'by' => $request->user()->id]);

        return response()->json(['message' => "{$user->name} est désormais administrateur."]);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);

        if ($user->id === $request->user()->id || $user->is_super_admin) {
            return response()->json(['message' => 'Les droits du super administrateur ne peuvent pas être retirés.'], 422);
        }

        if (! $user->is_admin) {
            return response()->json(['message' => 'Cette personne n\'est pas administrateur.'], 422);
        }

        $user->forceFill(['is_admin' => false])->save();
        $this->securityLogger->warning('admin.revoked', ['user_id' => $user->id, 'by' => $request->user()->id]);

        return response()->json(['message' => "Les droits d'administration de {$user->name} ont été retirés."]);
    }

    /**
     * Envoie immediatement un e-mail de test au super administrateur pour
     * verifier la configuration SMTP (le resultat est connu tout de suite).
     */
    public function testMail(Request $request): JsonResponse
    {
        $user = $request->user();

        try {
            Mail::to($user->email)->send(new ManoirNotificationMail(
                mailSubject: 'Test d\'envoi — Le Manoir',
                title: 'L\'envoi des e-mails fonctionne',
                greeting: 'Bonjour '.$user->name.',',
                paragraphs: ['Ce message confirme que le site peut envoyer des e-mails (validation des demandes, confirmations de paiement, invitations).'],
            ));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'L\'e-mail de test n\'a pas pu être envoyé. Vérifiez la configuration SMTP (MAIL_*) du serveur.',
            ], 502);
        }

        return response()->json(['message' => "E-mail de test envoyé à {$user->email}."]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentInvitation(AdminInvitation $invitation): array
    {
        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'name' => $invitation->fullName(),
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
        ];
    }
}
