"use client";

import {
  BadgeCheck,
  Hourglass,
  Mail,
  MailCheck,
  Search,
  Shield,
  ShieldCheck,
  UserMinus,
  UserPlus,
  X
} from "lucide-react";
import { FormEvent, useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { useReauthentication } from "@/components/account/SecurityPanel";
import { AdminCard } from "@/components/dashboard/admin/AdminShell";
import Modal, { ModalActions, ModalButton } from "@/components/ui/Modal";
import NotFoundView from "@/components/ui/NotFoundView";
import { useAuth } from "@/context/AuthContext";
import { useToast } from "@/context/ToastContext";
import {
  ApiError,
  api,
  type AdminCandidate,
  type AdminInvitationItem,
  type AdministratorItem
} from "@/lib/api";
import { initialsOf } from "@/lib/site";
import { cn } from "@/lib/utils";

const formatAdded = (value: string | null) =>
  value
    ? new Date(value).toLocaleDateString("fr-FR", {
        day: "2-digit",
        month: "short",
        year: "numeric"
      })
    : "—";

const formatExpiry = (value: string) =>
  new Date(value).toLocaleString("fr-FR", {
    day: "2-digit",
    month: "2-digit",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit"
  });

const fieldInput = "glass-input h-11 w-full rounded-xl px-4 text-sm outline-none";

type Confirmation =
  { kind: "revoke"; admin: AdministratorItem } | { kind: "promote"; user: AdminCandidate } | null;

/**
 * Équipe d'administration : réservée au super administrateur. Inviter un
 * administrateur (lien pour choisir son mot de passe), promouvoir un compte
 * existant, retirer des droits et tester l'envoi des e-mails.
 */
export default function AdministratorsPage() {
  const { user } = useAuth();
  if (!user?.is_super_admin) return <NotFoundView />;
  return <AdministratorsContent />;
}

function AdministratorsContent() {
  const { showToast } = useToast();
  const { run, prompt } = useReauthentication();

  const [administrators, setAdministrators] = useState<AdministratorItem[]>([]);
  const [invitations, setInvitations] = useState<AdminInvitationItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [testing, setTesting] = useState(false);
  const [confirmation, setConfirmation] = useState<Confirmation>(null);
  const [busy, setBusy] = useState(false);

  const firstNameRef = useRef<HTMLInputElement>(null);

  const load = useCallback(async () => {
    try {
      const data = await api.getAdministrators();
      setAdministrators(data.administrators);
      setInvitations(data.invitations);
    } catch (error) {
      showToast(
        error instanceof Error ? error.message : "Impossible de charger l'équipe.",
        "error"
      );
    } finally {
      setLoading(false);
    }
  }, [showToast]);

  useEffect(() => {
    void load();
  }, [load]);

  const fail = (error: unknown, fallback: string) =>
    showToast(error instanceof Error ? error.message : fallback, "error");

  const testMail = async () => {
    setTesting(true);
    try {
      const { message } = await api.sendAdminTestMail();
      showToast(message, "success");
    } catch (error) {
      fail(error, "L'e-mail de test n'a pas pu être envoyé.");
    } finally {
      setTesting(false);
    }
  };

  const cancelInvitation = async (invitation: AdminInvitationItem) => {
    try {
      const { message } = await api.cancelAdminInvitation(invitation.id);
      showToast(message, "success");
      setInvitations((list) => list.filter((item) => item.id !== invitation.id));
    } catch (error) {
      fail(error, "Impossible d'annuler l'invitation.");
    }
  };

  const confirmAction = async () => {
    if (!confirmation) return;
    setBusy(true);
    try {
      const result = await run(() =>
        confirmation.kind === "revoke"
          ? api.revokeAdministrator(confirmation.admin.id)
          : api.promoteAdministrator(confirmation.user.id)
      );
      if (result) {
        showToast(result.message, "success");
        setConfirmation(null);
        await load();
      }
    } catch (error) {
      fail(error, "L'action n'a pas abouti.");
    } finally {
      setBusy(false);
    }
  };

  const pending = invitations.length;

  return (
    <div className="space-y-6">
      {prompt}

      {/* En-tête */}
      <div className="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold text-cream sm:text-3xl">
            Administrateurs
          </h1>
          <p className="mt-1 text-sm text-cream/60">
            Les personnes qui peuvent gérer les réservations, les appartements et les clients du
            Manoir.
          </p>
        </div>
        <div className="flex flex-wrap gap-3">
          <button
            type="button"
            onClick={testMail}
            disabled={testing}
            className="inline-flex h-11 items-center gap-2 rounded-xl border border-gold/20 px-4 text-sm font-semibold text-cream/85 transition hover:border-gold/50 hover:text-gold-light disabled:opacity-60"
          >
            {testing ? <Spinner /> : <MailCheck size={17} />}
            Tester l&apos;envoi des e-mails
          </button>
          <button
            type="button"
            onClick={() => firstNameRef.current?.focus()}
            className="inline-flex h-11 items-center gap-2 rounded-xl bg-gradient-to-br from-gold-light to-gold px-4 text-sm font-bold text-night transition hover:brightness-105"
          >
            <UserPlus size={17} />
            Inviter un administrateur
          </button>
        </div>
      </div>

      {/* Indicateurs */}
      <div className="grid gap-4 sm:grid-cols-2 xl:max-w-3xl">
        <StatCard
          icon={<Shield size={22} />}
          tone="success"
          label="Administrateurs"
          value={loading ? "…" : String(administrators.length)}
        />
        <StatCard
          icon={<Hourglass size={22} />}
          tone="warning"
          label="Invitations en attente"
          value={loading ? "…" : String(pending)}
          detail={
            loading
              ? undefined
              : pending === 0
                ? "Tous les comptes sont actifs"
                : "En attente du choix du mot de passe"
          }
        />
      </div>

      <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
        <div className="min-w-0 space-y-6">
          {/* Équipe */}
          <AdminCard className="overflow-hidden">
            <CardHeading
              title="Équipe d'administration"
              aside={`${administrators.length} compte${administrators.length > 1 ? "s" : ""}`}
            />
            {loading ? (
              <ListSkeleton />
            ) : (
              <ul className="divide-y divide-gold/10">
                {administrators.map((admin) => (
                  <li
                    key={admin.id}
                    className="flex flex-col gap-4 px-5 py-4 sm:flex-row sm:items-center sm:px-6"
                  >
                    <Avatar name={admin.name} />
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <p className="font-semibold text-cream">{admin.name}</p>
                        {admin.is_self && <Pill tone="neutral">Vous</Pill>}
                        {admin.is_super_admin && <Pill tone="gold">Super administrateur</Pill>}
                        {admin.email_verified && (
                          <Pill tone="success">
                            <BadgeCheck size={13} /> E-mail confirmé
                          </Pill>
                        )}
                      </div>
                      <p className="truncate text-sm text-cream/65">{admin.email}</p>
                      <p className="text-xs text-cream/45">
                        Ajouté le {formatAdded(admin.created_at)}
                      </p>
                    </div>
                    {!admin.is_self && !admin.is_super_admin && (
                      <button
                        type="button"
                        onClick={() => setConfirmation({ kind: "revoke", admin })}
                        className="action-danger inline-flex h-10 shrink-0 items-center gap-2 rounded-lg border px-4 text-sm font-semibold transition"
                      >
                        <UserMinus size={16} /> Retirer les droits
                      </button>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </AdminCard>

          {/* Invitations en attente */}
          {!loading && pending > 0 && (
            <AdminCard className="overflow-hidden">
              <CardHeading title="Invitations en attente" aside={`${pending}`} />
              <ul className="divide-y divide-gold/10">
                {invitations.map((invitation) => (
                  <li
                    key={invitation.id}
                    className="flex flex-col gap-4 px-5 py-4 sm:flex-row sm:items-center sm:px-6"
                  >
                    <span className="flex size-12 shrink-0 items-center justify-center rounded-full bg-gold/15 text-gold-light">
                      <Mail size={20} />
                    </span>
                    <div className="min-w-0 flex-1">
                      <p className="font-semibold text-cream">{invitation.name}</p>
                      <p className="truncate text-sm text-cream/65">{invitation.email}</p>
                      <p className="text-xs text-cream/45">
                        Lien valable jusqu&apos;au {formatExpiry(invitation.expires_at)}
                      </p>
                    </div>
                    <button
                      type="button"
                      onClick={() => void cancelInvitation(invitation)}
                      className="action-secondary inline-flex h-10 shrink-0 items-center gap-2 rounded-lg border px-4 text-sm font-semibold transition"
                    >
                      <X size={16} /> Annuler
                    </button>
                  </li>
                ))}
              </ul>
            </AdminCard>
          )}

          <PromoteCard
            onPromote={(candidate) => setConfirmation({ kind: "promote", user: candidate })}
          />
        </div>

        <InviteCard firstNameRef={firstNameRef} run={run} onInvited={load} />
      </div>

      <Modal
        open={confirmation !== null}
        onClose={() => setConfirmation(null)}
        busy={busy}
        tone={confirmation?.kind === "revoke" ? "danger" : "success"}
        icon={confirmation?.kind === "revoke" ? UserMinus : ShieldCheck}
        title={
          confirmation?.kind === "revoke"
            ? "Retirer les droits d'administration"
            : "Promouvoir administrateur"
        }
        description={
          confirmation?.kind === "revoke"
            ? `${confirmation.admin.name} n'aura plus accès à l'administration. Son compte reste actif.`
            : confirmation?.kind === "promote"
              ? `${confirmation.user.name} pourra gérer les réservations, les appartements et les clients. Un e-mail l'en informera.`
              : undefined
        }
      >
        <ModalActions className="mt-0">
          <ModalButton variant="secondary" onClick={() => setConfirmation(null)} disabled={busy}>
            Annuler
          </ModalButton>
          <ModalButton
            variant={confirmation?.kind === "revoke" ? "danger" : "success"}
            onClick={() => void confirmAction()}
            disabled={busy}
          >
            {busy
              ? "Patientez…"
              : confirmation?.kind === "revoke"
                ? "Oui, retirer les droits"
                : "Oui, promouvoir"}
          </ModalButton>
        </ModalActions>
      </Modal>
    </div>
  );
}

/* ------------------------------------------------------------------------ */

function InviteCard({
  firstNameRef,
  run,
  onInvited
}: {
  firstNameRef: React.RefObject<HTMLInputElement | null>;
  run: <T>(action: () => Promise<T>) => Promise<T | null>;
  onInvited: () => Promise<void>;
}) {
  const { showToast } = useToast();
  const [firstName, setFirstName] = useState("");
  const [lastName, setLastName] = useState("");
  const [email, setEmail] = useState("");
  const [emailError, setEmailError] = useState("");
  const [sending, setSending] = useState(false);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setEmailError("");
    setSending(true);
    try {
      const result = await run(() =>
        api.inviteAdministrator({
          first_name: firstName.trim(),
          last_name: lastName.trim(),
          email: email.trim()
        })
      );
      if (result) {
        showToast(result.message, "success");
        setFirstName("");
        setLastName("");
        setEmail("");
        await onInvited();
      }
    } catch (error) {
      const fieldError =
        error instanceof ApiError
          ? (error.data.errors as Record<string, string[]> | undefined)?.email?.[0]
          : undefined;
      if (fieldError) setEmailError(fieldError);
      else
        showToast(
          error instanceof Error ? error.message : "L'invitation n'a pas pu être envoyée.",
          "error"
        );
    } finally {
      setSending(false);
    }
  };

  return (
    <AdminCard className="overflow-hidden xl:sticky xl:top-24">
      <CardHeading title="Inviter un administrateur" icon={<UserPlus size={18} />} />
      <form onSubmit={submit} className="space-y-5 p-5 sm:p-6">
        <Field label="Prénom" htmlFor="invite-first-name">
          <input
            ref={firstNameRef}
            id="invite-first-name"
            value={firstName}
            onChange={(event) => setFirstName(event.target.value)}
            required
            minLength={2}
            autoComplete="off"
            className={fieldInput}
          />
        </Field>
        <Field label="Nom" htmlFor="invite-last-name">
          <input
            id="invite-last-name"
            value={lastName}
            onChange={(event) => setLastName(event.target.value)}
            required
            minLength={2}
            autoComplete="off"
            className={fieldInput}
          />
        </Field>
        <Field label="Adresse e-mail" htmlFor="invite-email">
          <input
            id="invite-email"
            type="email"
            value={email}
            onChange={(event) => {
              setEmail(event.target.value);
              if (emailError) setEmailError("");
            }}
            required
            placeholder="prenom.nom@exemple.com"
            autoComplete="off"
            aria-invalid={Boolean(emailError)}
            aria-describedby={emailError ? "invite-email-error" : undefined}
            className={cn(fieldInput, emailError && "!border-red-500/70")}
          />
          {emailError && (
            <p id="invite-email-error" role="alert" className="mt-1.5 text-xs text-red-500">
              {emailError}
            </p>
          )}
        </Field>

        <p className="flex gap-3 rounded-xl border border-gold/15 bg-white/5 p-4 text-sm leading-6 text-cream/70">
          <Mail size={17} className="mt-1 shrink-0 text-gold-light" />
          <span>
            Un e-mail contenant un lien pour choisir son mot de passe lui est envoyé. Le lien est
            valable <strong className="text-cream">24 heures</strong>.
          </span>
        </p>

        <button
          type="submit"
          disabled={sending}
          className="flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-gradient-to-br from-gold-light to-gold text-sm font-bold text-night transition hover:brightness-105 disabled:opacity-60"
        >
          {sending ? <Spinner /> : <UserPlus size={17} />}
          Envoyer l&apos;invitation
        </button>
      </form>
    </AdminCard>
  );
}

function PromoteCard({ onPromote }: { onPromote: (candidate: AdminCandidate) => void }) {
  const [search, setSearch] = useState("");
  const [results, setResults] = useState<AdminCandidate[]>([]);
  const [searching, setSearching] = useState(false);

  useEffect(() => {
    const term = search.trim();
    if (term.length < 2) {
      setResults([]);
      return;
    }
    let cancelled = false;
    setSearching(true);
    const timer = window.setTimeout(() => {
      api
        .searchAdminCandidates(term)
        .then(({ users }) => !cancelled && setResults(users))
        .catch(() => !cancelled && setResults([]))
        .finally(() => !cancelled && setSearching(false));
    }, 300);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
    };
  }, [search]);

  return (
    <AdminCard className="overflow-hidden">
      <div className="border-b border-gold/10 px-5 py-4 sm:px-6">
        <h2 className="text-lg font-semibold text-cream">Promouvoir un compte existant</h2>
        <p className="mt-0.5 text-sm text-cream/55">
          Recherchez un client déjà inscrit pour lui donner les droits d&apos;administration.
        </p>
      </div>
      <div className="space-y-4 p-5 sm:p-6">
        <label className="relative block">
          <span className="sr-only">Rechercher un client</span>
          <Search
            size={17}
            className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-cream/40"
          />
          <input
            type="search"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            placeholder="Nom ou adresse e-mail…"
            className={cn(fieldInput, "pl-11")}
          />
        </label>

        {searching && <p className="text-sm text-cream/50">Recherche…</p>}
        {!searching && search.trim().length >= 2 && results.length === 0 && (
          <p className="text-sm text-cream/50">Aucun client ne correspond à cette recherche.</p>
        )}
        {results.length > 0 && (
          <ul className="divide-y divide-gold/10 rounded-xl border border-gold/15">
            {results.map((candidate) => (
              <li key={candidate.id} className="flex items-center gap-4 px-4 py-3">
                <Avatar name={candidate.name} small />
                <div className="min-w-0 flex-1">
                  <p className="truncate font-medium text-cream">{candidate.name}</p>
                  <p className="truncate text-sm text-cream/60">{candidate.email}</p>
                </div>
                <button
                  type="button"
                  onClick={() => onPromote(candidate)}
                  className="action-success inline-flex h-9 shrink-0 items-center gap-2 rounded-lg border px-3 text-sm font-semibold transition"
                >
                  <ShieldCheck size={15} /> Promouvoir
                </button>
              </li>
            ))}
          </ul>
        )}
      </div>
    </AdminCard>
  );
}

/* ------------------------------------------------------------------------ */

function CardHeading({ title, aside, icon }: { title: string; aside?: string; icon?: ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3 border-b border-gold/10 px-5 py-4 sm:px-6">
      <h2 className="flex items-center gap-2 text-lg font-semibold text-cream">
        {icon && <span className="text-gold-light">{icon}</span>}
        {title}
      </h2>
      {aside && <span className="text-sm text-cream/50">{aside}</span>}
    </div>
  );
}

function StatCard({
  icon,
  tone,
  label,
  value,
  detail
}: {
  icon: ReactNode;
  tone: "success" | "warning";
  label: string;
  value: string;
  detail?: string;
}) {
  return (
    <AdminCard className="flex h-full items-start gap-4 p-5 sm:p-6">
      <span
        className={cn(
          "flex size-12 shrink-0 items-center justify-center rounded-2xl",
          tone === "success" ? "bg-olive/15 text-olive-light" : "bg-gold/15 text-gold-light"
        )}
      >
        {icon}
      </span>
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-cream/55">{label}</p>
        <p className="mt-1 font-display text-3xl font-semibold text-cream">{value}</p>
        {detail && <p className="mt-1 text-sm text-cream/55">{detail}</p>}
      </div>
    </AdminCard>
  );
}

function Avatar({ name, small = false }: { name: string; small?: boolean }) {
  return (
    <span
      className={cn(
        "flex shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-gold-light to-gold font-semibold text-night",
        small ? "size-10 text-sm" : "size-12 text-base"
      )}
    >
      {initialsOf(name)}
    </span>
  );
}

function Pill({ tone, children }: { tone: "neutral" | "success" | "gold"; children: ReactNode }) {
  return (
    <span
      className={cn(
        "inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-medium",
        tone === "success" && "border-olive/40 bg-olive/10 text-olive-light",
        tone === "gold" && "border-gold/40 bg-gold/10 text-gold-light",
        tone === "neutral" && "border-gold/20 bg-white/5 text-cream/75"
      )}
    >
      {children}
    </span>
  );
}

function Field({
  label,
  htmlFor,
  children
}: {
  label: string;
  htmlFor: string;
  children: ReactNode;
}) {
  return (
    <div>
      <label htmlFor={htmlFor} className="mb-1.5 block text-sm font-medium text-cream/85">
        {label}
        <span className="ml-0.5 text-red-500">*</span>
      </label>
      {children}
    </div>
  );
}

function ListSkeleton() {
  return (
    <div className="space-y-3 p-5 sm:p-6">
      {[0, 1, 2].map((index) => (
        <div key={index} className="h-14 animate-pulse rounded-xl bg-white/5" />
      ))}
    </div>
  );
}

function Spinner() {
  return (
    <span
      aria-hidden
      className="inline-block size-4 animate-spin rounded-full border-2 border-current border-t-transparent"
    />
  );
}
