"use client";

import { CircleAlert, Eye, EyeOff } from "lucide-react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { FormEvent, Suspense, useEffect, useState } from "react";
import AuthShell, { AuthField, AuthSubmit } from "@/components/auth/AuthShell";
import { useAuth } from "@/context/AuthContext";
import { useToast } from "@/context/ToastContext";
import { api } from "@/lib/api";

type Invitation = { email: string; first_name: string; last_name: string };

const SHELL = {
  image: "/assets/hero_detail.jpg",
  headline: "Bienvenue dans l'équipe du Manoir.",
  bare: true
} as const;

/**
 * Invitation d'administrateur (lien reçu par mail) : l'invité choisit son
 * mot de passe ; son compte est créé et il arrive dans l'administration.
 */
function InvitationContent() {
  const searchParams = useSearchParams();
  const { acceptInvitation } = useAuth();
  const { showToast } = useToast();
  const email = (searchParams.get("email") || "").trim();
  const token = searchParams.get("token") || "";

  const [invitation, setInvitation] = useState<Invitation | null>(null);
  const [invalid, setInvalid] = useState(false);
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!email || !token) {
      setInvalid(true);
      return;
    }
    api
      .getAdminInvitation(email, token)
      .then(setInvitation)
      .catch(() => setInvalid(true));
  }, [email, token]);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (password.length < 8) {
      showToast("Le mot de passe doit contenir au moins 8 caractères.", "error");
      return;
    }
    if (password !== confirmation) {
      showToast("Les deux mots de passe ne correspondent pas.", "error");
      return;
    }
    setSaving(true);
    try {
      await acceptInvitation(email, token, password, confirmation);
    } catch (error) {
      showToast(
        error instanceof Error ? error.message : "L'invitation n'a pas pu être acceptée.",
        "error"
      );
      setSaving(false);
    }
  };

  if (invalid) {
    return (
      <AuthShell
        {...SHELL}
        title="Invitation invalide ou expirée"
        subtitle="Ce lien d'invitation ne fonctionne plus (il est valable 24 heures et une seule fois). Demandez une nouvelle invitation au super administrateur."
      >
        <div className="space-y-6">
          <div className="flex size-16 items-center justify-center rounded-full border border-terracotta/40 bg-terracotta/15 text-terracotta-light">
            <CircleAlert className="size-7" />
          </div>
          <Link
            href="/auth/login"
            className="flex h-12 w-full items-center justify-center rounded-full bg-gradient-to-br from-gold-light to-gold text-sm font-bold tracking-wide text-night transition hover:brightness-105"
          >
            Aller à la connexion
          </Link>
        </div>
      </AuthShell>
    );
  }

  if (!invitation) {
    return (
      <AuthShell {...SHELL} title="Invitation" subtitle="Vérification de votre invitation…">
        <div role="status" className="flex items-center gap-3 text-sm text-cream/70">
          <span className="inline-block size-6 animate-spin rounded-full border-[3px] border-gold border-t-transparent" />
          Un instant…
        </div>
      </AuthShell>
    );
  }

  const toggle = (
    <button
      type="button"
      onClick={() => setShowPassword((value) => !value)}
      aria-label={showPassword ? "Masquer le mot de passe" : "Afficher le mot de passe"}
      className="grid size-9 place-items-center rounded-full text-cream/45 transition hover:text-gold-light"
    >
      {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
    </button>
  );

  return (
    <AuthShell
      {...SHELL}
      title={`Bienvenue, ${invitation.first_name}`}
      subtitle="Vous êtes invité(e) à administrer Le Manoir. Choisissez votre mot de passe pour activer votre accès."
    >
      <form onSubmit={submit} className="space-y-5">
        <AuthField label="Adresse e-mail" id="email" value={invitation.email} readOnly disabled />
        <AuthField
          label="Mot de passe"
          id="password"
          type={showPassword ? "text" : "password"}
          autoComplete="new-password"
          value={password}
          onChange={(event) => setPassword(event.target.value)}
          required
          minLength={8}
          placeholder="8 caractères minimum, lettres et chiffres"
          trailing={toggle}
        />
        <AuthField
          label="Confirmer le mot de passe"
          id="password_confirmation"
          type={showPassword ? "text" : "password"}
          autoComplete="new-password"
          value={confirmation}
          onChange={(event) => setConfirmation(event.target.value)}
          required
        />
        <AuthSubmit loading={saving}>Activer mon accès</AuthSubmit>
      </form>
    </AuthShell>
  );
}

export default function InvitationPage() {
  return (
    <Suspense fallback={null}>
      <InvitationContent />
    </Suspense>
  );
}
