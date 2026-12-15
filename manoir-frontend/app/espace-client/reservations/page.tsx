"use client";

import { Eye, Pencil, Plus, Star, X } from "lucide-react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { Suspense, useCallback, useEffect, useRef, useState } from "react";
import DataTable, {
  IconAction,
  TableBadge,
  useLocalTable,
  type DataTableColumn
} from "@/components/dashboard/admin/DataTable";
import { ClientPageHeader } from "@/components/dashboard/client/ClientShell";
import CancelReservationModal from "@/components/reservations/CancelReservationModal";
import EditReservationModal from "@/components/reservations/EditReservationModal";
import ReservationDetail from "@/components/reservations/ReservationDetail";
import ReviewModal from "@/components/reservations/ReviewModal";
import { errorMessage, isRetryableError } from "@/components/reservations/useIdempotentIntent";
import { useAuth } from "@/context/AuthContext";
import { useToast } from "@/context/ToastContext";
import {
  ApiError,
  api,
  type PaymentResult,
  type Reservation,
  type ReservationStatus
} from "@/lib/api";
import { clearPendingFeexPay, readPendingFeexPay, safeReference } from "@/lib/feexpaySdk";
import {
  effectiveStatus,
  formatShortDay,
  formatStayPeriod,
  reservationHref,
  reservationRef,
  reservationTitle,
  statusLabels,
  todayIso,
  reservationStatusColor
} from "@/lib/reservationDisplay";

/** Annulable jusqu'au jour de l'arrivée tant que rien n'est payé. */
const CANCELLABLE: ReservationStatus[] = ["EN_ATTENTE", "VALIDEE_PAIEMENT_REQUIS"];

const statusBadge = reservationStatusColor;

/** Retour FeexPay : vérification répétée le temps que le prestataire conclue. */
const RETURN_POLL_INTERVAL_MS = 4000;
const RETURN_POLL_DURATION_MS = 60 * 1000;

const PAYMENT_SUCCESS_MESSAGE = "Paiement confirmé. Votre Bon de Séjour est disponible.";
const PAYMENT_FAILED_MESSAGE =
  "Le paiement n'a pas abouti. Aucun montant n'a été validé : vous pouvez réessayer.";
const PAYMENT_PENDING_MESSAGE = "Votre paiement est encore en cours de vérification chez FeexPay.";

/** Paiement relu dans l'URL après un retour FeexPay. */
type ReturnedPayment = {
  paymentId: number;
  reference: string | null;
  outcome?: "success" | "failed";
  /** Réservation à rafraîchir (le paiement d'une prolongation la concerne aussi). */
  reservationId: string | null;
};

/**
 * Un retour FeexPay est-il présent dans l'URL ? Lu dès le premier rendu pour
 * que le panneau de paiement n'ouvre pas une nouvelle tentative avant que la
 * page ait vérifié le paiement revenu.
 */
function hasReturnedPayment(): boolean {
  if (typeof window === "undefined") return false;
  const paymentId = Number.parseInt(
    new URLSearchParams(window.location.search).get("payment") ?? "",
    10
  );
  return Number.isInteger(paymentId) && paymentId > 0;
}

export default function ReservationsPage() {
  // useSearchParams impose une frontière Suspense avec l'export statique.
  return (
    <Suspense fallback={<PageLoader />}>
      <ReservationsContent />
    </Suspense>
  );
}

function PageLoader() {
  return (
    <div className="flex min-h-[50vh] items-center justify-center">
      <div className="h-10 w-10 animate-spin rounded-full border-[3px] border-gold border-t-transparent" />
    </div>
  );
}

function ReservationsContent() {
  const { user } = useAuth();
  const { showToast } = useToast();
  const router = useRouter();
  const searchParams = useSearchParams();
  // `payer` : anciens liens (« Réserver » ouvrait directement le paiement).
  const selectedId = searchParams.get("reservation") ?? searchParams.get("payer");

  const [reservations, setReservations] = useState<Reservation[]>([]);
  const [loading, setLoading] = useState(true);
  const [nowMs, setNowMs] = useState(() => Date.now());
  const [cancellingReservation, setCancellingReservation] = useState<Reservation | null>(null);
  const [reviewingReservation, setReviewingReservation] = useState<Reservation | null>(null);
  const [editingReservation, setEditingReservation] = useState<Reservation | null>(null);
  const [cancelling, setCancelling] = useState(false);
  const missingFetched = useRef<string | null>(null);
  const [missingFailed, setMissingFailed] = useState(false);
  /** Retour FeexPay en cours : le panneau de paiement attend la vérification. */
  const [verifyingReturn, setVerifyingReturn] = useState(hasReturnedPayment);
  /** Dernier retour FeexPay, conservé pour « Vérifier à nouveau ». */
  const [returnedPayment, setReturnedPayment] = useState<ReturnedPayment | null>(null);
  /** Le paiement n'est toujours pas conclu : le panneau propose de revérifier. */
  const [returnPending, setReturnPending] = useState(false);
  /** Incrémenté après un retour : recharge les prolongations de la réservation. */
  const [extensionsRefreshKey, setExtensionsRefreshKey] = useState(0);
  const handledReturn = useRef<string | null>(null);

  const upsert = useCallback((reservation: Reservation) => {
    setReservations((list) =>
      list.some((item) => item.id === reservation.id)
        ? list.map((item) => (item.id === reservation.id ? reservation : item))
        : [reservation, ...list]
    );
  }, []);

  const loadReservations = useCallback(async () => {
    try {
      setReservations(await api.getMyReservations());
    } catch (error) {
      showToast(errorMessage(error, "Impossible de charger vos réservations."), "error");
    } finally {
      setLoading(false);
    }
  }, [showToast]);

  const refreshOne = useCallback(
    async (id: number | string): Promise<boolean> => {
      try {
        upsert(await api.getReservation(String(id)));
        return true;
      } catch (error) {
        if (error instanceof ApiError && error.status === 404) {
          showToast("Cette réservation est introuvable.", "error");
          router.replace("/espace-client/reservations");
          return false;
        }
        showToast(errorMessage(error, "Impossible d'actualiser la réservation."), "error");
        return false;
      }
    },
    [upsert, showToast, router]
  );

  useEffect(() => {
    if (user) loadReservations();
  }, [user, loadReservations]);

  /**
   * Vérifie un paiement revenu de FeexPay (carte bancaire ou Mobile Money).
   *
   * Le serveur est la seule source fiable. Tant que le prestataire n'a pas
   * conclu, on réinterroge ; au-delà du délai, le panneau de paiement reste
   * bloqué et propose « Vérifier à nouveau » (pas de second paiement).
   */
  const verifyReturn = useCallback(
    async (info: ReturnedPayment) => {
      setVerifyingReturn(true);
      setReturnPending(false);

      const deadline = Date.now() + RETURN_POLL_DURATION_MS;
      let result: PaymentResult | null = null;
      let lastError: unknown = null;

      for (;;) {
        try {
          result = await api.verifyPayment(info.paymentId, info.reference, info.outcome);
          lastError = null;
          if (result.payment.status !== "pending") break;
        } catch (error) {
          lastError = error;
          // Erreur définitive : inutile de réessayer.
          if (!isRetryableError(error)) break;
        }
        const remaining = deadline - Date.now();
        if (remaining <= 0) break;
        await new Promise((resolve) =>
          window.setTimeout(resolve, Math.min(RETURN_POLL_INTERVAL_MS, remaining))
        );
      }

      if (!result) {
        showToast(errorMessage(lastError, "Le paiement n'a pas pu être vérifié."), "error");
      } else if (result.payment.status === "success") {
        clearPendingFeexPay();
        showToast(PAYMENT_SUCCESS_MESSAGE, "success");
      } else if (result.payment.status === "failed") {
        clearPendingFeexPay();
        showToast(PAYMENT_FAILED_MESSAGE, "error");
      } else {
        setReturnPending(true);
        showToast(PAYMENT_PENDING_MESSAGE, "info");
      }

      const targetReservation = info.reservationId ?? result?.payment.reservation_id;
      if (targetReservation) {
        await refreshOne(targetReservation);
      } else {
        await loadReservations();
      }
      // Le paiement d'une prolongation change la liste des prolongations.
      setExtensionsRefreshKey((key) => key + 1);

      if (result?.payment.status !== "pending") {
        setReturnedPayment(null);
        setVerifyingReturn(false);
      }
    },
    [showToast, refreshOne, loadReservations]
  );

  /**
   * Retour depuis FeexPay : la page relit `payment`, `payment_result` et `ref`,
   * vérifie le paiement côté serveur, puis affiche un toast. L'URL est nettoyée
   * pour qu'un rechargement ne relance pas la vérification.
   */
  useEffect(() => {
    // Attend la liste initiale : la vérification ne doit pas être écrasée par
    // un chargement plus ancien.
    if (loading) return;
    const rawPaymentId = searchParams.get("payment");
    if (!rawPaymentId) return;
    const paymentId = Number.parseInt(rawPaymentId, 10);
    if (!Number.isInteger(paymentId) || paymentId <= 0) return;
    if (handledReturn.current === rawPaymentId) return;
    handledReturn.current = rawPaymentId;

    const pending = readPendingFeexPay();
    const samePending = pending?.paymentId === paymentId ? pending : null;
    const urlReference = safeReference(searchParams.get("ref"));
    const reference = urlReference ?? samePending?.reference ?? null;
    const resultParam = searchParams.get("payment_result");
    const outcome =
      resultParam === "success" || resultParam === "failed" ? resultParam : samePending?.outcome;

    const cleaned = new URL(window.location.href);
    cleaned.searchParams.delete("payment");
    cleaned.searchParams.delete("ref");
    cleaned.searchParams.delete("payment_result");
    window.history.replaceState(window.history.state, "", cleaned.toString());

    const info: ReturnedPayment = {
      paymentId,
      reference,
      outcome,
      reservationId: searchParams.get("reservation") ?? searchParams.get("payer")
    };
    setReturnedPayment(info);
    void verifyReturn(info);
  }, [loading, searchParams, verifyReturn]);

  // Rafraîchit le classement « en cours / historique » (délais qui expirent).
  useEffect(() => {
    const timer = window.setInterval(() => setNowMs(Date.now()), 30_000);
    return () => window.clearInterval(timer);
  }, []);

  const selected = selectedId
    ? reservations.find((item) => String(item.id) === selectedId)
    : undefined;

  // Lien direct vers une réservation absente de la liste (masquée, ou tout juste créée).
  useEffect(() => {
    if (loading || !selectedId || selected || missingFetched.current === selectedId) return;
    missingFetched.current = selectedId;
    setMissingFailed(false);
    refreshOne(selectedId).then((found) => setMissingFailed(!found));
  }, [loading, selectedId, selected, refreshOne]);

  const handleConfirmCancellation = async (reason?: string) => {
    if (!cancellingReservation || cancelling) return;
    setCancelling(true);
    try {
      const response = await api.cancelReservation(
        cancellingReservation.id.toString(),
        reason
      );
      upsert({ ...cancellingReservation, ...response.reservation });
      showToast("Votre réservation a été annulée.", "success");
      setCancellingReservation(null);
    } catch (error) {
      showToast(errorMessage(error, "L'annulation a échoué."), "error");
    } finally {
      setCancelling(false);
    }
  };

  // Retirer de l'historique ne supprime rien : la réservation et ses documents
  // restent en base et consultables par l'administration.
  const canCancel = (reservation: Reservation) => {
    const status = effectiveStatus(reservation, nowMs);
    const arrival = reservation.check_in.slice(0, 10);
    // Séjour payé : jusqu'à la veille de l'arrivée, avec un motif.
    if (status === "SEJOUR_PAYE") return todayIso(nowMs) < arrival;
    return CANCELLABLE.includes(status) && todayIso(nowMs) <= arrival;
  };

  const table = useLocalTable(reservations, {
    initialSort: "created",
    initialDirection: "desc",
    searchText: (reservation) =>
      [
        reservationRef(reservation),
        reservationTitle(reservation),
        statusLabels[effectiveStatus(reservation, nowMs)],
        formatStayPeriod(reservation),
        formatShortDay(reservation.created_at)
      ].join(" "),
    sortValue: (reservation, key) => {
      if (key === "created") return new Date(reservation.created_at).getTime();
      if (key === "check_in") return reservation.check_in;
      if (key === "status") return statusLabels[effectiveStatus(reservation, nowMs)];
      return null;
    }
  });

  const columns: DataTableColumn<Reservation>[] = [
    {
      key: "ref",
      header: "Réf.",
      sortKey: "created",
      render: (reservation) => (
        <span className="font-medium text-cream">{reservationRef(reservation)}</span>
      )
    },
    {
      key: "room",
      header: "Appartement",
      render: (reservation) => (
        <span className="font-medium text-cream">{reservationTitle(reservation)}</span>
      )
    },
    {
      key: "check_in",
      header: "Séjour",
      sortKey: "check_in",
      render: (reservation) => formatStayPeriod(reservation)
    },
    {
      key: "status",
      header: "Statut",
      sortKey: "status",
      render: (reservation) => {
        const status = effectiveStatus(reservation, nowMs);
        return <TableBadge tone={statusBadge[status]}>{statusLabels[status]}</TableBadge>;
      }
    },
    {
      key: "created",
      header: "Demandée le",
      sortKey: "created",
      render: (reservation) => formatShortDay(reservation.created_at)
    },
    {
      key: "actions",
      header: "Actions",
      align: "center",
      render: (reservation) => (
        <div className="flex items-center justify-end gap-2">
          <IconAction
            label="Voir la réservation"
            icon={Eye}
            href={reservationHref(reservation.id)}
          />
          {reservation.status === "EN_ATTENTE" && (
            <IconAction
              label="Modifier ma demande"
              icon={Pencil}
              tone="warning"
              onClick={() => setEditingReservation(reservation)}
            />
          )}
          {reservation.can_review && (
            <IconAction
              label={reservation.review ? "Modifier mon avis" : "Donner mon avis"}
              icon={Star}
              tone="warning"
              onClick={() => setReviewingReservation(reservation)}
            />
          )}
          {canCancel(reservation) && (
            <IconAction
              label="Annuler la réservation"
              icon={X}
              tone="danger"
              onClick={() => setCancellingReservation(reservation)}
            />
          )}
        </div>
      )
    }
  ];

  const editModal = (
    <EditReservationModal
      reservation={editingReservation}
      onClose={() => setEditingReservation(null)}
      onSaved={(updated) => {
        if (editingReservation) upsert({ ...editingReservation, ...updated });
        setEditingReservation(null);
      }}
    />
  );

  const reviewModal = (
    <ReviewModal
      reservation={reviewingReservation}
      onClose={() => setReviewingReservation(null)}
      onSaved={(review) => {
        if (reviewingReservation) upsert({ ...reviewingReservation, review });
        setReviewingReservation(null);
      }}
    />
  );

  if (loading) {
    return <PageLoader />;
  }

  const cancelModal = (
    <CancelReservationModal
      reservation={cancellingReservation}
      cancelling={cancelling}
      onClose={() => setCancellingReservation(null)}
      onConfirm={handleConfirmCancellation}
    />
  );

  /* --------------------------------- Détail --------------------------------- */

  if (selectedId) {
    if (!selected) {
      if (!missingFailed) return <PageLoader />;
      return (
        <div className="glass-warm glass-edge rounded-3xl px-6 py-16 text-center">
          <p className="font-semibold text-cream">Impossible d&apos;afficher cette réservation.</p>
          <div className="mt-6 flex flex-wrap justify-center gap-3">
            <button
              type="button"
              onClick={() => {
                setMissingFailed(false);
                refreshOne(selectedId).then((found) => setMissingFailed(!found));
              }}
              className="rounded-full bg-gradient-to-br from-gold-light to-gold px-6 py-3 text-xs font-bold uppercase tracking-[0.16em] text-night"
            >
              Réessayer
            </button>
            <Link
              href="/espace-client/reservations"
              className="rounded-xl border border-gold/20 px-6 py-3 text-xs font-bold uppercase tracking-[0.16em] text-cream"
            >
              Mes réservations
            </Link>
          </div>
        </div>
      );
    }

    return (
      <div className="relative text-cream">
        <ReservationDetail
          reservation={selected}
          status={effectiveStatus(selected, nowMs)}
          canCancel={canCancel(selected)}
          verifyingPayment={verifyingReturn}
          onRetryPaymentVerification={
            returnPending && returnedPayment ? () => void verifyReturn(returnedPayment) : undefined
          }
          extensionsRefreshKey={extensionsRefreshKey}
          onRefresh={() => refreshOne(selected.id)}
          onCancel={() => setCancellingReservation(selected)}
          onEdit={
            selected.status === "EN_ATTENTE" ? () => setEditingReservation(selected) : undefined
          }
          onReview={selected.can_review ? () => setReviewingReservation(selected) : undefined}
          // La confirmation est annoncée par le panneau de paiement lui-même.
          onPaid={() => void refreshOne(selected.id)}
        />
        {cancelModal}
        {editModal}
        {reviewModal}
      </div>
    );
  }

  /* ---------------------------------- Liste --------------------------------- */

  return (
    <div className="relative text-cream">
      <ClientPageHeader
        title="Mes réservations"
        description="Toutes vos demandes de réservation et leur suivi."
        action={
          <Link
            href="/rooms"
            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-full bg-gradient-to-br from-gold-light to-gold px-5 py-3 text-sm font-bold text-night transition hover:brightness-105"
          >
            <Plus size={16} />
            Nouvelle réservation
          </Link>
        }
      />

      <DataTable
        {...table}
        title="Historique des réservations"
        columns={columns}
        rowKey={(reservation) => reservation.id}
        searchPlaceholder="Rechercher une réservation…"
        emptyTitle={reservations.length ? "Aucun résultat" : "Aucune réservation"}
        emptyMessage={
          reservations.length
            ? "Modifiez votre recherche pour trouver ce que vous cherchez."
            : "Choisissez un appartement et vos dates : votre demande apparaîtra ici."
        }
      />

      {cancelModal}
      {editModal}
      {reviewModal}
    </div>
  );
}
