"use client";

import { Eye, Pencil, Plus, X } from "lucide-react";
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
import {
  PAYMENT_ABANDONED_MESSAGE,
  PAYMENT_FAILED_MESSAGE,
  PAYMENT_SUCCESS_MESSAGE
} from "@/components/reservations/PaymentPanel";
import ReservationDetail from "@/components/reservations/ReservationDetail";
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
import { MY_RESERVATIONS, loadWithMemory, recall } from "@/lib/memoryCache";
import { clearPendingFeexPay, readPendingFeexPay, safeReference } from "@/lib/feexpaySdk";
import {
  goingBackDelay,
  hasPendingReturn,
  returnedPaymentId,
  takeReturn
} from "@/lib/paymentReturn";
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
import Reference from "@/components/ui/Reference";

/** Annulable jusqu'au jour de l'arrivée tant que rien n'est payé. */
const CANCELLABLE: ReservationStatus[] = [
  "EN_ATTENTE",
  "VALIDEE_PAIEMENT_REQUIS",
  "PAIEMENT_EN_COURS"
];

const statusBadge = reservationStatusColor;

/** Retour de paiement : vérification répétée le temps que le prestataire conclue. */
const RETURN_POLL_INTERVAL_MS = 4000;
const RETURN_POLL_DURATION_MS = 60 * 1000;
const RETURN_SLOW_INTERVAL_MS = 10 * 1000;
/** Attente maximale du rechargement des prolongations avant le toast. */
const EXTENSIONS_WAIT_MS = 10 * 1000;

const PAYMENT_PENDING_MESSAGE = "Paiement en attente de confirmation.";

/** Prestataires dont le bouton « Payer » rouvre la même transaction. */
const RESUMABLE_PROVIDERS = ["moneroo", "fedapay"];

/**
 * La page de paiement ramène un client sans paiement abouti : une seule
 * vérification suffit, inutile d'attendre l'opérateur. Le statut affiché
 * vient toujours du serveur (échec seulement si le prestataire a refusé).
 */
function returnedWithoutPayment(params: URLSearchParams): boolean {
  // Moneroo ajoute `paymentId` et `paymentStatus` : « initiated » si le client
  // n'a rien fait, « pending » si l'opérateur n'a pas encore répondu.
  if (params.has("paymentId")) {
    const status = params.get("paymentStatus") ?? params.get("status") ?? "";
    return !["success", "pending"].includes(status);
  }
  // FedaPay : le bouton « Annuler » ramène avec `status=pending`.
  const status = params.get("status") ?? "";
  return !["approved", "transferred"].includes(status);
}

/** Paiement relu dans l'URL après un retour du prestataire. */
type ReturnedPayment = {
  paymentId: number;
  reference: string | null;
  outcome?: "success" | "failed";
  /** Réseau renvoyé par la fenêtre FeexPay. */
  network?: string;
  /** Le client revient sans paiement abouti : pas d'attente de l'opérateur. */
  unpaid: boolean;
  /** Réservation à rafraîchir (le paiement d'une prolongation la concerne aussi). */
  reservationId: string | null;
};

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

  // Une réservation ouverte (paiement, délai) attend toujours l'état du serveur.
  const [kept] = useState(() => (selectedId ? undefined : recall<Reservation[]>(MY_RESERVATIONS)));
  const [reservations, setReservations] = useState<Reservation[]>(kept ?? []);
  const [loading, setLoading] = useState(kept === undefined);
  const [nowMs, setNowMs] = useState(() => Date.now());
  const [cancellingReservation, setCancellingReservation] = useState<Reservation | null>(null);
  const [editingReservation, setEditingReservation] = useState<Reservation | null>(null);
  const [cancelling, setCancelling] = useState(false);
  const missingFetched = useRef<string | null>(null);
  const [missingFailed, setMissingFailed] = useState(false);
  /** Retour de paiement en cours : le panneau de paiement attend la vérification. */
  const [verifyingReturn, setVerifyingReturn] = useState(hasPendingReturn);
  /** Incrémenté après un retour : recharge les prolongations de la réservation. */
  const [extensionsRefreshKey, setExtensionsRefreshKey] = useState(0);
  const extensionsKey = useRef(0);
  /** Attente du rechargement des prolongations demandé après un retour. */
  const extensionsWaiter = useRef<{ key: number; resolve: () => void } | null>(null);
  const onExtensionsRefreshed = useCallback((key: number | undefined) => {
    const waiter = extensionsWaiter.current;
    if (waiter && waiter.key === key) {
      extensionsWaiter.current = null;
      waiter.resolve();
    }
  }, []);
  /**
   * Recharge les prolongations ; résolue quand elles sont à jour à l'écran
   * (au plus tard après EXTENSIONS_WAIT_MS, si la section n'est pas affichée).
   */
  const refreshExtensions = useCallback((wait: boolean): Promise<void> => {
    const key = extensionsKey.current + 1;
    extensionsKey.current = key;
    const done = wait
      ? new Promise<void>((resolve) => {
          extensionsWaiter.current = { key, resolve };
          window.setTimeout(resolve, EXTENSIONS_WAIT_MS);
        })
      : Promise.resolve();
    setExtensionsRefreshKey(key);
    return done;
  }, []);
  /** Incrémenté quand un retour de paiement est prêt à être traité. */
  const [returnCheck, setReturnCheck] = useState(0);
  /** Vérification d'un retour en cours. */
  const processing = useRef(false);
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  const upsert = useCallback((reservation: Reservation) => {
    setReservations((list) =>
      list.some((item) => item.id === reservation.id)
        ? list.map((item) => (item.id === reservation.id ? reservation : item))
        : [reservation, ...list]
    );
  }, []);

  const loadReservations = useCallback(async () => {
    try {
      await loadWithMemory(
        MY_RESERVATIONS,
        () => api.getMyReservations(),
        (list, fresh) => {
          if (fresh) setReservations(list);
        }
      );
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
   * Vérifie un paiement revenu du prestataire (carte bancaire ou Mobile Money).
   *
   * Le serveur est la seule source fiable. Tant que le prestataire n'a pas
   * conclu, on réinterroge. Au-delà du délai, Moneroo et FedaPay rendent le
   * bouton « Payer » (il rouvre la même transaction, donc pas de second
   * paiement) ; pour les autres, le panneau reste bloqué et la vérification
   * continue, plus espacée.
   */
  const verifyReturn = useCallback(
    async (info: ReturnedPayment) => {
      setVerifyingReturn(true);

      const deadline = Date.now() + RETURN_POLL_DURATION_MS;
      let result: PaymentResult | null = null;
      let lastError: unknown = null;
      let pendingAnnounced = false;

      for (;;) {
        try {
          result = await api.verifyPayment(
            info.paymentId,
            info.reference,
            info.outcome,
            info.network
          );
          lastError = null;
          if (result.payment.status !== "pending" || info.unpaid) break;
        } catch (error) {
          lastError = error;
          // Erreur définitive : inutile de réessayer.
          if (!isRetryableError(error)) break;
        }
        const late = Date.now() >= deadline;
        if (late && (!result || RESUMABLE_PROVIDERS.includes(result.payment.provider))) break;
        if (late && !pendingAnnounced) {
          pendingAnnounced = true;
          showToast(PAYMENT_PENDING_MESSAGE, "info");
        }
        await new Promise((resolve) =>
          window.setTimeout(resolve, late ? RETURN_SLOW_INTERVAL_MS : RETURN_POLL_INTERVAL_MS)
        );
        if (!mounted.current) return;
      }

      // Paiement conclu, ou rien n'a été soumis : le retour est traité.
      if (result && (result.payment.status !== "pending" || info.unpaid)) clearPendingFeexPay();

      // La page est mise à jour avant le toast : il n'annonce le résultat
      // qu'une fois la vérification terminée à l'écran.
      const targetReservation = info.reservationId ?? result?.payment.reservation_id;
      if (targetReservation) {
        await refreshOne(targetReservation);
      } else {
        await loadReservations();
      }
      // Le paiement d'une prolongation change la liste des prolongations :
      // on attend qu'elle soit rechargée.
      await refreshExtensions(
        result?.payment.status === "success" && result.payment.stay_extension_id != null
      );
      if (!mounted.current) return;

      if (!result) {
        showToast(errorMessage(lastError, "Le paiement n'a pas pu être vérifié."), "error");
      } else if (result.payment.status === "success") {
        showToast(PAYMENT_SUCCESS_MESSAGE, "success");
      } else if (result.payment.status === "to_refund") {
        showToast(result.message, "error");
      } else if (result.payment.status === "failed") {
        showToast(PAYMENT_FAILED_MESSAGE, "error");
      } else if (info.unpaid) {
        // Rien n'a été soumis : le paiement reste en attente, à reprendre.
        showToast(PAYMENT_ABANDONED_MESSAGE, "info");
      } else {
        showToast(PAYMENT_PENDING_MESSAGE, "info");
      }

      processing.current = false;
      setVerifyingReturn(false);
    },
    [showToast, refreshOne, loadReservations, refreshExtensions]
  );

  /** Lit un retour de FeexPay (`payment_result`, `ref`), de Moneroo ou de FedaPay. */
  const processReturn = useCallback(
    (params: URLSearchParams) => {
      const paymentId = returnedPaymentId(params);
      if (!paymentId) {
        setVerifyingReturn(false);
        return;
      }
      const pending = readPendingFeexPay();
      const samePending = pending?.paymentId === paymentId ? pending : null;
      const resultParam = params.get("payment_result");

      const reference = safeReference(params.get("ref")) ?? samePending?.reference ?? null;

      // Seul FeexPay annonce `payment_result`. Un refus sans référence : aucune
      // transaction n'existe chez FeexPay, il n'y a donc rien à attendre.
      const unpaid = resultParam
        ? resultParam === "failed" && !reference
        : returnedWithoutPayment(params);
      const announced =
        resultParam === "success" || resultParam === "failed" ? resultParam : samePending?.outcome;

      void verifyReturn({
        paymentId,
        reference,
        outcome: unpaid ? undefined : announced,
        network: samePending?.network,
        unpaid,
        reservationId: params.get("reservation") ?? params.get("payer")
      });
    },
    [verifyReturn]
  );

  // Page de départ restaurée telle quelle par le navigateur.
  useEffect(() => {
    const handlePageShow = (event: PageTransitionEvent) => {
      if (!event.persisted || !hasPendingReturn()) return;
      setVerifyingReturn(true);
      setReturnCheck((count) => count + 1);
    };
    window.addEventListener("pageshow", handlePageShow);
    return () => window.removeEventListener("pageshow", handlePageShow);
  }, []);

  useEffect(() => {
    // Attend la liste initiale : la vérification ne doit pas être écrasée par
    // un chargement plus ancien.
    if (loading) return;
    // Le navigateur recule vers la page de départ, qui traitera le retour. S'il
    // ne l'a pas fait après ce délai, on le traite ici.
    const delay = goingBackDelay();
    if (delay > 0) {
      const timer = window.setTimeout(() => setReturnCheck((count) => count + 1), delay);
      return () => window.clearTimeout(timer);
    }
    const params = takeReturn();
    if (params) {
      processing.current = true;
      processReturn(params);
    } else if (!processing.current) {
      // Retour déjà annoncé : rien à redire, le bouton « Payer » revient.
      setVerifyingReturn(false);
    }
  }, [loading, returnCheck, processReturn]);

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
      const response = await api.cancelReservation(cancellingReservation.id.toString(), reason);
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
    // Séjour payé : avant l'arrivée comme pendant le séjour, jusqu'à la veille
    // du départ, avec un motif.
    if (status === "SEJOUR_PAYE") return todayIso(nowMs) < reservation.check_out.slice(0, 10);
    // Heure limite passée : le prestataire doit d'abord répondre.
    const confirming =
      status === "PAIEMENT_EN_COURS" &&
      new Date(reservation.payment_deadline ?? "").getTime() <= nowMs;
    return CANCELLABLE.includes(status) && !confirming && todayIso(nowMs) <= arrival;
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
        <Reference className="font-medium text-cream">{reservationRef(reservation)}</Reference>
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
        <div className="glass-warm rounded-3xl px-6 py-16 text-center">
          <p className="font-semibold text-cream">Impossible d&apos;afficher cette réservation.</p>
          <div className="mt-6 flex flex-wrap justify-center gap-3">
            <button
              type="button"
              onClick={() => {
                setMissingFailed(false);
                refreshOne(selectedId).then((found) => setMissingFailed(!found));
              }}
              className="rounded-full bg-gold px-6 py-3 text-sm font-semibold text-night"
            >
              Réessayer
            </button>
            <Link
              href="/espace-client/reservations"
              className="rounded-xl border border-gold/20 px-6 py-3 text-xs font-bold text-cream"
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
          extensionsRefreshKey={extensionsRefreshKey}
          onExtensionsRefreshed={onExtensionsRefreshed}
          onRefresh={() => refreshOne(selected.id)}
          onCancel={() => setCancellingReservation(selected)}
          onEdit={
            selected.status === "EN_ATTENTE" ? () => setEditingReservation(selected) : undefined
          }
          // La confirmation est annoncée par le panneau de paiement, une fois
          // la réservation actualisée.
          onPaid={() => refreshOne(selected.id)}
        />
        {cancelModal}
        {editModal}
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
            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-full bg-gold px-5 py-3 text-sm font-semibold text-night transition hover:brightness-105"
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
    </div>
  );
}
