"use client";

import {
  ArrowLeft,
  Calendar,
  CheckCircle2,
  FileText,
  Hourglass,
  Mail,
  Pencil,
  Users,
  X,
  XCircle
} from "lucide-react";
import Link from "next/link";
import type { ReactNode } from "react";
import type { Reservation, ReservationStatus } from "@/lib/api";
import {
  apartmentHref,
  availableDocuments,
  countNights,
  documentHref,
  documentLabels,
  formatCurrency,
  formatDateTime,
  formatDay,
  isPaidStatus,
  isPaymentOpen,
  reservationRef,
  reservationTitle,
  statusLabels,
  statusTone,
  stayAmountOf,
  stayPeriods,
  wasPaid
} from "@/lib/reservationDisplay";
import { cn } from "@/lib/utils";
import { StatusStepper, stepForStatus } from "./BookingStepper";
import DeadlineCountdown from "./DeadlineCountdown";
import ExtensionSection from "./ExtensionSection";
import PaymentPanel from "./PaymentPanel";
import VoucherButton from "./VoucherButton";
import Reference from "@/components/ui/Reference";

/** Détail d'une réservation : où en est-elle, et quelle est la prochaine action. */
/** Bouton d'action du détail (retour, modifier, annuler), à fond plein. */
const detailButton =
  "inline-flex h-9 items-center gap-2 rounded-lg px-4 text-xs font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-gold/70";

export default function ReservationDetail({
  reservation,
  status,
  canCancel,
  verifyingPayment = false,
  extensionsRefreshKey,
  onExtensionsRefreshed,
  onRefresh,
  onCancel,
  onEdit,
  onPaid
}: {
  reservation: Reservation;
  /** Statut affiché (un délai de paiement dépassé est montré comme expiré). */
  status: ReservationStatus;
  canCancel: boolean;
  /** Un retour FeexPay est en cours de vérification : le paiement attend. */
  verifyingPayment?: boolean;
  /** Change après un retour FeexPay : recharge les prolongations. */
  extensionsRefreshKey?: number;
  /** Prolongations rechargées après un retour de paiement. */
  onExtensionsRefreshed?: (refreshKey: number | undefined) => void;
  onRefresh: () => void | Promise<unknown>;
  onCancel: () => void;
  /** Demande en attente : ouvre la fenêtre de modification. */
  onEdit?: () => void;
  /** Actualise la page après un paiement ; le toast de succès attend sa fin. */
  onPaid: () => void | Promise<unknown>;
}) {
  const amount = stayAmountOf(reservation);
  const showExtensions = isPaidStatus(status) && Boolean(reservation.room_id);
  // Un seul séjour : une prolongation payée repousse seulement le départ
  // (check_out) et n'ajoute que ses nuits au montant.
  const stay = {
    checkIn: reservation.check_in,
    checkOut: reservation.check_out,
    nights: countNights(reservation.check_in, reservation.check_out),
    amount
  };
  const { nights } = stay;

  return (
    <div className="tones-manoir space-y-6">
      <Link href="/espace-client/reservations" className={cn(detailButton, "action-secondary")}>
        <ArrowLeft size={16} /> Toutes mes réservations
      </Link>

      <article className="glass-warm space-y-8 rounded-3xl p-5 sm:p-8">
        <header>
          <div className="flex items-start justify-between gap-3">
            <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2">
              <p className="text-xs text-cream/45">
                Réservation{" "}
                <Reference className="text-[13px] font-medium text-cream/80">
                  {reservationRef(reservation)}
                </Reference>
              </p>
              <span
                className={cn(
                  "rounded-full border px-3 py-1 text-xs font-bold",
                  statusTone(status)
                )}
              >
                {statusLabels[status]}
              </span>
            </div>
            <div className="flex shrink-0 items-center gap-2">
              {onEdit && (
                <button
                  type="button"
                  onClick={onEdit}
                  title="Modifier ma demande"
                  className={cn(detailButton, "action-warning")}
                >
                  <Pencil size={16} /> Modifier
                </button>
              )}
              {canCancel && (
                <button
                  type="button"
                  onClick={onCancel}
                  title="Annuler ma réservation"
                  className={cn(detailButton, "action-danger")}
                >
                  <X size={16} /> Annuler
                </button>
              )}
            </div>
          </div>
          <h2 className="mt-2 font-display text-2xl font-bold text-cream sm:text-3xl">
            {reservationTitle(reservation)}
          </h2>
        </header>

        {/* Réservation close : le panneau ci-dessous l'explique déjà, pas de bandeau en double. */}
        {!stepForStatus(status).failure && <StatusStepper status={status} />}

        <div className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_300px]">
          <div className="min-w-0 space-y-6">
            <StatusPanel
              reservation={reservation}
              status={status}
              amount={amount}
              verifyingPayment={verifyingPayment}
              onRefresh={onRefresh}
              onPaid={onPaid}
            />

            {showExtensions && (
              <div className="border-t border-gold/10 pt-6">
                <ExtensionSection
                  reservation={reservation}
                  onReservationChanged={onRefresh}
                  verifyingPayment={verifyingPayment}
                  refreshKey={extensionsRefreshKey}
                  onRefreshed={onExtensionsRefreshed}
                />
              </div>
            )}
          </div>

          <aside className="space-y-4 border-t border-gold/15 pt-6 lg:border-l lg:border-t-0 lg:pl-8 lg:pt-0">
            <InfoRow
              icon={<Calendar size={16} />}
              label="Arrivée"
              value={formatDay(stay.checkIn, {
                weekday: "short",
                day: "numeric",
                month: "long",
                year: "numeric"
              })}
            />
            <InfoRow
              icon={<Calendar size={16} />}
              label="Départ"
              value={formatDay(stay.checkOut, {
                weekday: "short",
                day: "numeric",
                month: "long",
                year: "numeric"
              })}
            />
            <InfoRow
              icon={<Users size={16} />}
              label="Séjour"
              value={`${reservation.guests} voyageur${reservation.guests > 1 ? "s" : ""}, ${nights} nuit${nights > 1 ? "s" : ""}`}
            />

            <div className="rounded-2xl border border-gold/30 bg-gold/[0.09] p-4">
              <p className="text-xs text-cream/45">Montant du séjour</p>
              <p className="mt-1 font-display text-2xl font-bold text-cream">
                {formatCurrency(stay.amount)}
              </p>
              {status === "CONFIRMEE" && reservation.deposit_amount ? (
                <p className="mt-1 text-xs text-cream/50">
                  Acompte versé : {formatCurrency(reservation.deposit_amount)}
                </p>
              ) : null}
            </div>

            {reservation.special_requests && (
              <div className="rounded-2xl border border-gold/15 bg-white/5 p-4">
                <p className="text-xs text-cream/60">Demandes spéciales</p>
                <p className="mt-1 whitespace-pre-line break-words text-sm font-semibold leading-6 text-cream">
                  {reservation.special_requests}
                </p>
              </div>
            )}

            {reservation.admin_notes && (
              <div className="rounded-2xl border border-gold/15 bg-white/5 p-4">
                <p className="text-xs text-cream/60">
                  {status === "REFUSEE" ? "Motif du refus" : "Message du Manoir"}
                </p>
                <p className="mt-1 whitespace-pre-line break-words text-sm font-semibold leading-6 text-cream">
                  {reservation.admin_notes}
                </p>
              </div>
            )}

            {availableDocuments(reservation).length > 0 && (
              <div className="space-y-2">
                <p className="text-xs text-cream/45">Autres documents</p>
                {availableDocuments(reservation).map((kind) => (
                  <Link
                    key={kind}
                    href={documentHref(reservation, kind)}
                    className="flex items-center gap-2 rounded-xl border border-gold/20 px-4 py-2.5 text-xs font-semibold text-cream transition hover:border-gold/40 hover:bg-white/10 hover:text-gold-light"
                  >
                    <FileText size={14} /> {documentLabels[kind]}
                  </Link>
                ))}
              </div>
            )}
          </aside>
        </div>
      </article>
    </div>
  );
}

function StatusPanel({
  reservation,
  status,
  amount,
  verifyingPayment,
  onRefresh,
  onPaid
}: {
  reservation: Reservation;
  status: ReservationStatus;
  amount: number;
  verifyingPayment: boolean;
  onRefresh: () => void | Promise<unknown>;
  onPaid: () => void | Promise<unknown>;
}) {
  if (status === "EN_ATTENTE") {
    return (
      <Panel icon={<Hourglass size={20} />} title="Demande envoyée, en attente de validation">
        <p>
          L&apos;équipe du Manoir vérifie votre demande. Vous recevrez un{" "}
          <strong className="text-cream">email</strong> dès qu&apos;elle sera validée : le paiement
          s&apos;ouvrira alors ici, avec un délai pour le régler.
        </p>
        <p className="mt-2 flex items-center gap-2 text-cream/55">
          <Mail size={14} /> Aucun paiement n&apos;est demandé pour l&apos;instant.
        </p>
      </Panel>
    );
  }

  if (isPaymentOpen(status)) {
    const processing = status === "PAIEMENT_EN_COURS";
    const deadlinePassed = reservation.payment_deadline
      ? new Date(reservation.payment_deadline).getTime() <= Date.now()
      : false;

    return (
      <div className="space-y-4">
        <Panel
          icon={<CheckCircle2 size={20} />}
          title={processing ? "Paiement en cours" : "Demande validée : réglez votre séjour"}
          tone="olive"
        >
          {processing ? (
            <p>
              Un paiement de {formatCurrency(amount)} a été lancé et vos dates sont bloquées.
              {!deadlinePassed && " S'il n'a pas abouti, vous pouvez le reprendre ci-dessous."}
            </p>
          ) : (
            <p>
              Bonne nouvelle : votre demande est acceptée. Réglez le séjour complet (
              {formatCurrency(amount)}) pour le confirmer. Votre Bon de Séjour sera disponible
              aussitôt le paiement reçu.
            </p>
          )}
        </Panel>
        {reservation.payment_deadline && !(processing && deadlinePassed) && (
          <DeadlineCountdown
            deadline={reservation.payment_deadline}
            startedAt={reservation.approved_at}
            onExpire={onRefresh}
          />
        )}
        <PaymentPanel
          target={{ kind: "reservation", id: reservation.id }}
          amount={amount}
          deadline={reservation.payment_deadline}
          processing={processing}
          onCheck={onRefresh}
          suspended={verifyingPayment}
          onSuccess={onPaid}
        />
      </div>
    );
  }

  if (isPaidStatus(status)) {
    // Un seul bouton : le Bon de Séjour le plus récent (les anciens restent
    // dans la page Factures).
    const periods = stayPeriods(reservation);
    const extended = periods.length > 1;
    const main = periods.findLast((period) => period.voucher)?.voucher ?? null;

    return (
      <Panel icon={<CheckCircle2 size={20} />} title="Séjour confirmé" tone="olive">
        {main ? (
          <div className="space-y-3">
            <p>
              Paiement reçu le {formatDateTime(main.issued_at)}.{" "}
              {extended
                ? `Votre départ est prévu le ${formatDay(reservation.check_out)}.`
                : "Présentez votre Bon de Séjour à votre arrivée."}
            </p>
            <div className="flex flex-wrap items-center gap-3">
              <VoucherButton voucherId={main.id} />
              <span className="text-xs text-cream/50">
                N°{" "}
                <Reference className="text-[13px] font-medium text-cream/80">
                  {main.number}
                </Reference>
              </span>
            </div>
          </div>
        ) : status === "CONFIRMEE" ? (
          <p>
            Votre réservation est confirmée par le versement de l&apos;acompte (ancienne formule).
          </p>
        ) : (
          <p>
            Paiement reçu. Votre Bon de Séjour est en cours de préparation : actualisez la page dans
            un instant.
          </p>
        )}
      </Panel>
    );
  }

  const finished = status === "LIBEREE";
  const messages: Partial<Record<ReservationStatus, string>> = {
    REFUSEE:
      "Votre demande n'a pas pu être acceptée. Consultez le motif du refus et choisissez d'autres dates si vous le souhaitez.",
    EXPIREE: reservation.payments?.some((payment) => payment.status === "to_refund")
      ? "Votre paiement est arrivé après le délai : il ne confirme pas votre séjour. L'équipe du Manoir vous contactera pour le remboursement."
      : "Le délai de paiement est dépassé : l'appartement a été remis à la location. Vous pouvez refaire une demande.",
    ANNULEE: wasPaid(reservation)
      ? "Ce séjour a été annulé. L'équipe du Manoir vous contactera pour la suite."
      : "Cette réservation a été annulée.",
    REMBOURSEE: "Le remboursement de cette réservation a été effectué.",
    LIBEREE: "Votre séjour est terminé. Merci d'avoir choisi Le Manoir."
  };

  return (
    <Panel
      icon={finished ? <CheckCircle2 size={20} /> : <XCircle size={20} />}
      title={statusLabels[status]}
      tone={finished ? "olive" : "terracotta"}
    >
      <p>{messages[status] ?? "Cette réservation est close."}</p>
      <Link
        href={apartmentHref(reservation)}
        className="mt-4 inline-flex items-center gap-2 rounded-full bg-gold px-5 py-2.5 text-xs font-bold text-night transition hover:brightness-105"
      >
        Nouvelle demande
      </Link>
    </Panel>
  );
}

/* Chaque panneau prend la teinte du Manoir qui correspond à son état. */
const panelTones = {
  gold: "border-gold/30 bg-gold/[0.08] [&_.panel-icon]:text-gold-light",
  olive: "border-olive/35 bg-olive/[0.09] [&_.panel-icon]:text-olive-light",
  terracotta: "border-terracotta/30 bg-terracotta/[0.08] [&_.panel-icon]:text-terracotta-light"
} as const;

function Panel({
  icon,
  title,
  tone = "gold",
  children
}: {
  icon: ReactNode;
  title: string;
  tone?: keyof typeof panelTones;
  children: ReactNode;
}) {
  return (
    <div className={cn("rounded-2xl border p-5", panelTones[tone])}>
      <div className="flex items-start gap-3">
        <span className="panel-icon mt-0.5 shrink-0">{icon}</span>
        <div className="min-w-0 flex-1 text-sm leading-6 text-cream/70">
          <p className="mb-1 font-semibold text-cream">{title}</p>
          {children}
        </div>
      </div>
    </div>
  );
}

function InfoRow({ icon, label, value }: { icon: ReactNode; label: string; value: string }) {
  return (
    <div className="flex items-center gap-3">
      <span className="flex w-5 shrink-0 justify-center text-cream/45">{icon}</span>
      <div className="min-w-0">
        <p className="text-xs text-cream/45">{label}</p>
        <p className="font-semibold text-cream first-letter:uppercase">{value}</p>
      </div>
    </div>
  );
}
