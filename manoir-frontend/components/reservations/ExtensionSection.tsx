"use client";

import { CalendarPlus, Info, Pencil, TriangleAlert, X } from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { IconAction } from "@/components/dashboard/admin/DataTable";
import Modal, { ModalActions, ModalButton } from "@/components/ui/Modal";
import { useToast } from "@/context/ToastContext";
import { api, type Reservation, type StayExtension } from "@/lib/api";
import {
  addDaysIso,
  countNights,
  extensionStatusLabels,
  extensionStatusTone,
  formatCurrency,
  formatDay,
  isPaymentOpen
} from "@/lib/reservationDisplay";
import { cn } from "@/lib/utils";
import BookingStepper from "./BookingStepper";
import DeadlineCountdown from "./DeadlineCountdown";
import PaymentPanel from "./PaymentPanel";
import { errorMessage, isRetryableError, useIdempotentIntent } from "./useIdempotentIntent";

type ExtensionsState = {
  extensions: StayExtension[];
  can_request: boolean;
  refusal_reason: string | null;
};

/**
 * Prolongation d'un séjour payé : demande, validation par l'équipe, puis
 * paiement de la prolongation, ajoutée à la facture du séjour.
 */
export default function ExtensionSection({
  reservation,
  onReservationChanged,
  verifyingPayment = false,
  refreshKey,
  onRefreshed
}: {
  reservation: Reservation;
  /** À appeler quand la réservation change côté serveur (nouvelle date de départ, facture mise à jour). */
  onReservationChanged: () => void | Promise<unknown>;
  /** Un retour FeexPay est en cours de vérification : le paiement attend. */
  verifyingPayment?: boolean;
  /** Change après un retour FeexPay : recharge les prolongations. */
  refreshKey?: number;
  /** Prolongations rechargées pour ce refreshKey (la page attend avant son toast). */
  onRefreshed?: (refreshKey: number | undefined) => void;
}) {
  const { showToast } = useToast();
  const [state, setState] = useState<ExtensionsState | null>(null);
  const [loadError, setLoadError] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  /** Demande en attente que le formulaire modifie ; null pour une nouvelle demande. */
  const [editing, setEditing] = useState<StayExtension | null>(null);
  const [newCheckOut, setNewCheckOut] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [formError, setFormError] = useState("");
  const [cancelTarget, setCancelTarget] = useState<StayExtension | null>(null);
  const [cancelling, setCancelling] = useState(false);
  const { keyFor, reset, run } = useIdempotentIntent();

  const confirmCancel = async () => {
    if (!cancelTarget) return;
    setCancelling(true);
    try {
      const response = await api.cancelStayExtension(cancelTarget.id);
      showToast(response.message || "Demande de prolongation annulée.", "success");
      setCancelTarget(null);
      await load();
    } catch (error) {
      showToast(errorMessage(error, "L'annulation de la prolongation a échoué."), "error");
    } finally {
      setCancelling(false);
    }
  };

  const load = useCallback(async () => {
    setLoadError("");
    try {
      setState(await api.getReservationExtensions(reservation.id));
    } catch (error) {
      setLoadError(errorMessage(error, "Impossible de charger vos prolongations."));
    }
  }, [reservation.id]);

  const onRefreshedRef = useRef(onRefreshed);
  onRefreshedRef.current = onRefreshed;

  useEffect(() => {
    void load().then(() => onRefreshedRef.current?.(refreshKey));
  }, [load, reservation.check_out, refreshKey]);

  const minDate = addDaysIso(reservation.check_out, 1);
  const pricePerNight = Number(
    reservation.room?.base_price ||
      (reservation.stay_amount
        ? reservation.stay_amount / countNights(reservation.check_in, reservation.check_out)
        : 0)
  );
  const addedNights =
    newCheckOut && newCheckOut >= minDate ? countNights(reservation.check_out, newCheckOut) : 0;

  const openForm = (extension: StayExtension | null = null) => {
    setEditing(extension);
    setNewCheckOut(extension ? extension.requested_check_out.slice(0, 10) : minDate);
    setFormError("");
    setFormOpen(true);
  };

  const submit = () =>
    run(async () => {
      if (!newCheckOut || newCheckOut <= reservation.check_out.slice(0, 10)) {
        setFormError("Choisissez une date de départ postérieure à la date actuelle.");
        return;
      }
      if (editing && newCheckOut === editing.requested_check_out.slice(0, 10)) {
        setFormError("C'est déjà la date demandée. Choisissez-en une autre.");
        return;
      }

      const key = keyFor(`${reservation.id}:${newCheckOut}`);
      setSubmitting(true);
      setFormError("");
      try {
        const response = editing
          ? await api.updateStayExtension(editing.id, newCheckOut)
          : await api.requestStayExtension(reservation.id, newCheckOut, key);
        reset();
        showToast(response.message, "success");
        setFormOpen(false);
        await load();
      } catch (error) {
        if (!isRetryableError(error)) reset();
        const message = errorMessage(
          error,
          editing ? "La modification a échoué." : "La demande de prolongation a échoué."
        );
        setFormError(message);
        if (editing) {
          // L'équipe a pu traiter la demande entre-temps : le formulaire se ferme alors.
          showToast(message, "error");
          await load();
        }
      } finally {
        setSubmitting(false);
      }
    });

  const extensions = state?.extensions ?? reservation.extensions ?? [];
  // Payée, une prolongation devient le séjour affiché en haut de la page.
  const requests = extensions.filter((extension) => extension.status !== "PAYEE");
  const formVisible =
    formOpen &&
    (!editing || extensions.some((e) => e.id === editing.id && e.status === "EN_ATTENTE"));

  return (
    <section className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h3 className="flex items-center gap-2 text-sm font-bold text-cream">
          <CalendarPlus size={16} className="text-gold-light" /> Prolonger mon séjour
        </h3>
        {state?.can_request && !formVisible && (
          <button
            type="button"
            onClick={() => openForm()}
            className="inline-flex items-center gap-2 rounded-full bg-gold px-4 py-2.5 text-xs font-bold text-night transition hover:brightness-105"
          >
            Demander une prolongation
          </button>
        )}
      </div>

      {loadError && <p className="text-xs text-terracotta-light">{loadError}</p>}

      {state && !state.can_request && state.refusal_reason && !formVisible && (
        <p className="flex gap-2 rounded-xl border border-gold/15 bg-white/5 p-3 text-xs leading-5 text-cream/60">
          <Info size={14} className="mt-0.5 shrink-0 text-gold/70" />
          {state.refusal_reason}
        </p>
      )}

      {formVisible && (
        <div className="space-y-4 rounded-2xl border border-gold/20 bg-white/5 p-4">
          <label className="block">
            <span className="mb-2 block text-xs font-semibold text-gold/80">
              Nouvelle date de départ (actuellement le {formatDay(reservation.check_out)})
            </span>
            <input
              type="date"
              min={minDate}
              value={newCheckOut}
              onChange={(event) => {
                setNewCheckOut(event.target.value);
                setFormError("");
              }}
              onClick={(event) => (event.currentTarget as HTMLInputElement).showPicker?.()}
              className="glass-input w-full cursor-pointer rounded-xl px-4 py-3.5 text-sm outline-none"
            />
          </label>

          {addedNights > 0 && (
            <div className="grid grid-cols-2 gap-3">
              <div className="rounded-xl border border-gold/10 bg-white/5 p-3">
                <p className="text-xs text-cream/45">Nuits ajoutées</p>
                <p className="mt-1 font-display text-lg font-bold text-cream">{addedNights}</p>
              </div>
              <div className="rounded-xl border border-olive/25 bg-olive/10 p-3">
                <p className="text-xs text-cream/45">Montant estimé</p>
                <p className="mt-1 font-display text-lg font-bold text-olive-light">
                  {formatCurrency(addedNights * pricePerNight)}
                </p>
              </div>
            </div>
          )}

          <p className="text-xs leading-5 text-cream/60">
            Rien à payer maintenant : l&apos;équipe du Manoir vérifie que l&apos;appartement reste
            libre, puis vous prévient par email. Le paiement de la prolongation s&apos;ouvrira ici
            après validation.
          </p>

          {formError && <p className="text-xs font-semibold text-terracotta-light">{formError}</p>}

          <div className="flex gap-3">
            <button
              type="button"
              disabled={submitting}
              onClick={() => setFormOpen(false)}
              className="flex-1 rounded-xl border border-gold/20 py-3 text-xs font-bold text-cream/70 transition hover:bg-white/5 disabled:opacity-50"
            >
              Annuler
            </button>
            <button
              type="button"
              disabled={submitting}
              onClick={submit}
              className="flex flex-1 items-center justify-center rounded-full bg-gold py-3 text-sm font-semibold text-night transition hover:brightness-105 disabled:opacity-50"
            >
              {submitting ? (
                <span className="inline-block h-4 w-4 animate-spin rounded-full border-2 border-night border-t-transparent" />
              ) : (
                <>{editing ? "Enregistrer la nouvelle date" : "Envoyer la demande"}</>
              )}
            </button>
          </div>
        </div>
      )}

      {requests.length > 0 && (
        <ul className="space-y-3">
          {requests.map((extension) => (
            <ExtensionItem
              key={extension.id}
              extension={extension}
              verifyingPayment={verifyingPayment}
              onPaid={() => Promise.all([load(), onReservationChanged()])}
              onExpired={load}
              onEdit={formVisible ? undefined : () => openForm(extension)}
              onCancel={() => setCancelTarget(extension)}
            />
          ))}
        </ul>
      )}

      <Modal
        open={cancelTarget !== null}
        onClose={() => setCancelTarget(null)}
        busy={cancelling}
        icon={TriangleAlert}
        tone="danger"
        title="Annuler ma demande de prolongation"
        description={
          cancelTarget
            ? `Votre départ restera prévu le ${formatDay(cancelTarget.previous_check_out)}. Aucun paiement n'a été effectué.`
            : undefined
        }
      >
        <ModalActions>
          <ModalButton
            variant="secondary"
            disabled={cancelling}
            onClick={() => setCancelTarget(null)}
          >
            Retour
          </ModalButton>
          <ModalButton variant="danger" disabled={cancelling} onClick={confirmCancel}>
            {cancelling ? "Annulation…" : "Oui, annuler la demande"}
          </ModalButton>
        </ModalActions>
      </Modal>
    </section>
  );
}

const EXTENSION_STEPS = ["Demande", "Validation", "Paiement", "Confirmé"];

/** Étape en cours d'une prolongation, dans EXTENSION_STEPS. */
const extensionSteps: Partial<Record<StayExtension["status"], number>> = {
  EN_ATTENTE: 1,
  VALIDEE_PAIEMENT_REQUIS: 2,
  PAIEMENT_EN_COURS: 2
};

function StayFact({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-xl border border-gold/10 bg-white/5 p-3">
      <dt className="text-xs text-cream/45">{label}</dt>
      <dd className="mt-1 font-semibold text-cream">{value}</dd>
    </div>
  );
}

function ExtensionItem({
  extension,
  verifyingPayment,
  onPaid,
  onExpired,
  onEdit,
  onCancel
}: {
  extension: StayExtension;
  verifyingPayment: boolean;
  onPaid: () => Promise<unknown>;
  onExpired: () => void;
  /** Changement de date (demande en attente) ; absent quand le formulaire est déjà ouvert. */
  onEdit?: () => void;
  /** Demande d'annulation (prolongation non payée). */
  onCancel: () => void;
}) {
  const pending = extension.status === "EN_ATTENTE";
  const processing = extension.status === "PAIEMENT_EN_COURS";
  const awaitingPayment = isPaymentOpen(extension.status);
  // Un paiement déjà parti garde ses nuits après l'heure limite.
  const afterDeadline =
    awaitingPayment && extension.payment_deadline
      ? new Date(extension.payment_deadline).getTime() <= Date.now()
      : false;
  const deadlinePassed = afterDeadline && !processing;
  // Refusée, annulée ou expirée : il n'y a pas de nouveau séjour à présenter.
  const step = deadlinePassed ? undefined : extensionSteps[extension.status];

  return (
    <li className="space-y-4 rounded-2xl border border-gold/15 bg-white/5 p-4">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0 space-y-1">
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
            <p className="font-semibold text-cream">
              {step === undefined
                ? `Prolongation jusqu'au ${formatDay(extension.requested_check_out)}`
                : "Nouveau séjour · prolongation"}
            </p>
            <span
              className={cn(
                "rounded-full border px-2.5 py-0.5 text-xs font-bold",
                extensionStatusTone(deadlinePassed ? "EXPIREE" : extension.status)
              )}
            >
              {extensionStatusLabels[deadlinePassed ? "EXPIREE" : extension.status]}
            </span>
          </div>
          <p className="text-xs text-cream/55">
            {step === undefined &&
              `${extension.nights} nuit${extension.nights > 1 ? "s" : ""} · ${formatCurrency(extension.amount)} · `}
            Demandé{step === undefined && "e"} le {formatDay(extension.created_at)}
          </p>
        </div>
        <div className="flex shrink-0 items-center gap-2">
          {pending && onEdit && (
            <IconAction label="Modifier la date" icon={Pencil} tone="warning" onClick={onEdit} />
          )}
          {(pending || (awaitingPayment && !afterDeadline)) && !verifyingPayment && (
            <IconAction label="Annuler la demande" icon={X} tone="danger" onClick={onCancel} />
          )}
        </div>
      </div>

      {step !== undefined && (
        <>
          <BookingStepper current={step} labels={EXTENSION_STEPS} />
          <dl className="grid grid-cols-2 gap-3">
            <StayFact label="Arrivée" value={formatDay(extension.previous_check_out)} />
            <StayFact label="Départ" value={formatDay(extension.requested_check_out)} />
            <StayFact label="Nuits" value={String(extension.nights)} />
            <StayFact label="Montant" value={formatCurrency(extension.amount)} />
          </dl>
        </>
      )}

      {pending && (
        <p className="text-xs leading-5 text-cream/60">
          Demande transmise à l&apos;équipe du Manoir. Vous recevrez un email dès sa validation ;
          rien n&apos;est à payer d&apos;ici là.
        </p>
      )}

      {extension.status === "REFUSEE" && (
        <p className="rounded-xl border border-terracotta/25 bg-terracotta/10 p-3 text-xs text-terracotta-light">
          {extension.admin_notes || "Aucun motif précisé."}
        </p>
      )}

      {awaitingPayment && !deadlinePassed && (
        <div className="space-y-3">
          {extension.admin_notes && (
            <p className="text-xs text-cream/60">{extension.admin_notes}</p>
          )}
          {extension.payment_deadline && (
            <DeadlineCountdown
              deadline={extension.payment_deadline}
              startedAt={extension.approved_at}
              label="Temps restant pour régler la prolongation"
              onExpire={onExpired}
            />
          )}
          <PaymentPanel
            target={{ kind: "extension", id: extension.id }}
            amount={extension.amount}
            deadline={extension.payment_deadline}
            processing={processing}
            onCheck={onExpired}
            suspended={verifyingPayment}
            onSuccess={onPaid}
          />
        </div>
      )}
    </li>
  );
}
