"use client";

import { CheckCircle2, Lock, RefreshCw, XCircle } from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { useToast } from "@/context/ToastContext";
import { ApiError, api, type PaymentResult } from "@/lib/api";
import {
  loadFeexPaySdk,
  prefillFeexPayModal,
  safeReference,
  savePendingFeexPay,
  setFeexPayCardReference,
  type FeexPayCallbackResponse,
  type FeexPaySdk
} from "@/lib/feexpaySdk";
import { formatCurrency } from "@/lib/reservationDisplay";
import { cn } from "@/lib/utils";
import VoucherButton from "./VoucherButton";
import { errorMessage, isRetryableError, useIdempotentIntent } from "./useIdempotentIntent";

export type PayTarget = { kind: "reservation"; id: number } | { kind: "extension"; id: number };

type PaymentInfo = PaymentResult["payment"];
type Phase =
  /** Bouton « Payer » prêt : affiché dès que la réservation est validée. */
  | "idle"
  /** Clic reçu : ouverture de la fenêtre FeexPay. */
  | "opening"
  /** Vérification serveur répétée (le client valide sur son téléphone). */
  | "verifying"
  /** Pas encore de confirmation après le délai de vérification. */
  | "waiting"
  | "success"
  | "failed"
  | "error"
  | "unavailable";

/** Vérification serveur répétée tant que FeexPay n'a pas conclu. */
const POLL_INTERVAL_MS = 4000;
const POLL_DURATION_MS = 2 * 60 * 1000;
/** Délai maximal d'ouverture de la fenêtre FeexPay (validation de la boutique). */
const OPEN_TIMEOUT_MS = 15 * 1000;

const SUCCESS_MESSAGE = "Paiement confirmé. Votre Bon de Séjour est disponible.";
/** Message affiché au client en cas d'échec (sans détail du prestataire). */
const FAILED_MESSAGE =
  "Le paiement n'a pas abouti. Aucun montant n'a été validé : vous pouvez réessayer.";

/** Instance FeexPay unique par page : dernier paiement initialisé. */
let feexpayOwner: string | null = null;

const sleep = (ms: number) => new Promise((resolve) => window.setTimeout(resolve, ms));

/**
 * Adresse de retour après paiement : la page courante (détail de la
 * réservation), avec le paiement à vérifier et le résultat annoncé.
 *
 * FeexPay y ajoute `ref` (référence de la transaction). La page relit ces
 * paramètres, vérifie le paiement côté serveur puis affiche le toast.
 */
function paymentReturnUrl(
  paymentId: number,
  result: "success" | "failed",
  reference?: string | null
): string {
  const url = new URL(window.location.href);
  url.searchParams.set("payment", String(paymentId));
  url.searchParams.set("payment_result", result);
  if (reference) {
    url.searchParams.set("ref", reference);
  } else {
    url.searchParams.delete("ref");
  }
  return url.toString();
}

/**
 * Retour immédiat sur la réservation, sans l'écran de résultat FeexPay
 * (« Fermer » / « Réessayer »). La page de retour vérifie le paiement et
 * affiche le toast de succès ou d'échec.
 */
function redirectToReturn(
  paymentId: number,
  outcome: "success" | "failed",
  reference: string | null
): void {
  // Le SDK affiche sa fenêtre de résultat juste après notre callback :
  // on la ferme et on la masque le temps de la navigation.
  window.FeexPayButton?.hideResultModal?.();
  window.FeexPayButton?.hidePaymentModal?.();
  document.documentElement.dataset.feexpayRedirect = "1";
  window.setTimeout(() => {
    delete document.documentElement.dataset.feexpayRedirect;
  }, 15000);
  window.location.assign(paymentReturnUrl(paymentId, outcome, reference));
}

function Spinner({ className }: { className?: string }) {
  return (
    <span
      aria-hidden
      className={cn(
        "inline-block size-5 animate-spin rounded-full border-[3px] border-night/30 border-t-night",
        className
      )}
    />
  );
}

/**
 * Paiement d'un séjour ou d'une prolongation dans la fenêtre officielle
 * FeexPay (SDK JavaScript), pré-remplie avec le compte du client.
 *
 * Le bouton « Payer » s'affiche immédiatement (le panneau n'est rendu que
 * pour une demande validée). En arrière-plan, la tentative est préparée et le
 * SDK chargé : au clic, la fenêtre FeexPay s'ouvre sans attente.
 *
 * Mobile Money : nom et e-mail du compte, numéro pré-rempli et modifiable.
 * Carte : le client choisit Visa / Mastercard et son pays, puis saisit sa
 * carte sur la page sécurisée FeexPay.
 *
 * Le serveur vérifie toujours le résultat annoncé (en LIVE) : rien n'est
 * deviné côté navigateur. Toast de succès ou d'échec sur la même page.
 */
export default function PaymentPanel({
  target,
  amount,
  disabled = false,
  disabledReason,
  suspended = false,
  onRetryVerification,
  onSuccess
}: {
  target: PayTarget;
  amount: number;
  disabled?: boolean;
  disabledReason?: string;
  /** Vérification d'un retour de paiement en cours : le panneau attend. */
  suspended?: boolean;
  /** Paiement toujours en attente : re-vérifier sans rouvrir un paiement. */
  onRetryVerification?: () => void;
  onSuccess?: (result: PaymentResult) => void;
}) {
  const [phase, setPhase] = useState<Phase>("idle");
  const [payment, setPayment] = useState<PaymentInfo | null>(null);
  const [voucher, setVoucher] = useState<PaymentResult["voucher"]>(null);
  const [error, setError] = useState("");
  const { keyFor, reset } = useIdempotentIntent();
  const { showToast } = useToast();

  const containerId = `feexpay-${target.kind}-${target.id}`;
  const mounted = useRef(true);
  const pollTimer = useRef<number | null>(null);
  /** Dernière tentative préparée (réutilisée au clic). */
  const prepared = useRef<PaymentResult | null>(null);
  /** Préparation en cours, partagée entre le chargement et le clic. */
  const preparing = useRef<Promise<PaymentResult | null> | null>(null);
  /** SDK FeexPay initialisé pour la tentative préparée. */
  const feexpayReady = useRef<Promise<FeexPaySdk> | null>(null);
  const onSuccessRef = useRef(onSuccess);
  onSuccessRef.current = onSuccess;
  const phaseRef = useRef(phase);
  phaseRef.current = phase;

  const stopPolling = () => {
    if (pollTimer.current) window.clearTimeout(pollTimer.current);
    pollTimer.current = null;
  };

  /** Applique la réponse du serveur ; vrai si le paiement est conclu. */
  const settle = useCallback(
    (result: PaymentResult): boolean => {
      if (!mounted.current) return true;
      setPayment(result.payment);
      if (result.payment.status === "success") {
        stopPolling();
        setVoucher(result.voucher);
        setPhase("success");
        showToast(SUCCESS_MESSAGE, "success");
        onSuccessRef.current?.(result);
        return true;
      }
      if (result.payment.status === "failed") {
        stopPolling();
        // Nouvel essai = nouvelle tentative de paiement.
        prepared.current = null;
        feexpayReady.current = null;
        reset();
        setError(FAILED_MESSAGE);
        setPhase("failed");
        showToast(FAILED_MESSAGE, "error");
        return true;
      }
      return false;
    },
    [reset, showToast]
  );

  /**
   * Vérification serveur : le serveur interroge FeexPay (LIVE), puis
   * revérifie tant que le paiement est en attente.
   */
  const verify = useCallback(
    async (paymentId: number, transactionId?: string | null, outcome?: "success" | "failed") => {
      stopPolling();
      setPhase("verifying");
      const until = Date.now() + POLL_DURATION_MS;

      const tick = async (announced?: string | null) => {
        try {
          const result = await api.verifyPayment(paymentId, announced, outcome);
          if (settle(result)) return;
        } catch (err) {
          if (!mounted.current) return;
          if (!isRetryableError(err)) {
            stopPolling();
            const message = errorMessage(err, "Le paiement n'a pas pu être vérifié.");
            setError(message);
            setPhase("error");
            showToast(message, "error");
            return;
          }
          // Coupure ponctuelle : nouvel essai au prochain passage.
        }
        if (!mounted.current) return;
        if (Date.now() < until) {
          // FeexPay peut ne pas connaître la transaction tout de suite : la
          // référence annoncée est renvoyée à chaque vérification.
          pollTimer.current = window.setTimeout(() => void tick(announced), POLL_INTERVAL_MS);
        } else {
          setPhase("waiting");
        }
      };

      await tick(transactionId);
    },
    [settle, showToast]
  );

  /** Résultat annoncé par la fenêtre FeexPay (succès, échec ou en attente). */
  const handleFeexPayResult = useCallback(
    (paymentId: number, response: FeexPayCallbackResponse) => {
      const reference = safeReference(response?.reference ?? response?.transaction_id);
      const status = String(response?.status ?? "").toUpperCase();
      const outcome =
        status === "SUCCESSFUL" || status === "SUCCESS"
          ? "success"
          : status === "FAILED"
            ? "failed"
            : undefined;

      // Relu par la page de retour si FeexPay redirige (callback_url).
      savePendingFeexPay({ paymentId, reference: reference ?? undefined, outcome });

      // Paiement conclu : retour direct avec toast, sans écran de confirmation.
      if (outcome) {
        redirectToReturn(paymentId, outcome, reference);
        return;
      }

      // Statut encore incertain (validation, en attente) : vérification serveur.
      if (!reference) return;
      void verify(paymentId, reference, outcome);
    },
    [verify]
  );
  const handleFeexPayResultRef = useRef(handleFeexPayResult);
  handleFeexPayResultRef.current = handleFeexPayResult;

  /** Charge et initialise le SDK FeexPay pour la tentative préparée. */
  const initFeexPay = useCallback(
    (result: PaymentResult): Promise<FeexPaySdk> => {
      const config = result.feexpay;
      if (!config) return Promise.reject(new Error("FeexPay n'est pas configuré."));
      const paymentId = result.payment.id;

      const ready = loadFeexPaySdk(config.sdk_url).then((sdk) => {
        sdk.init(containerId, {
          id: config.shop_id,
          amount: config.amount,
          token: config.token,
          mode: config.mode,
          currency: config.currency,
          custom_id: config.custom_id,
          description: config.description,
          callback_info: config.callback_info,
          // Notre bouton ouvre la fenêtre : pas de bouton FeexPay ajouté.
          custom_button: true,
          id_custom_button: `${containerId}-trigger`,
          // Retour sur la page de la réservation (carte ou Mobile Money) : la
          // page vérifie le paiement côté serveur et affiche un toast.
          callback_url: paymentReturnUrl(paymentId, "success"),
          error_callback_url: paymentReturnUrl(paymentId, "failed"),
          callback: (response) => handleFeexPayResultRef.current(paymentId, response)
        });
        feexpayOwner = `${containerId}:${paymentId}`;
        return sdk;
      });

      feexpayReady.current = ready;
      return ready;
    },
    [containerId]
  );

  /** Prépare (ou repropose) la tentative ; une seule préparation à la fois. */
  const prepare = useCallback((): Promise<PaymentResult | null> => {
    if (preparing.current) return preparing.current;

    const signature = `${target.kind}:${target.id}:${amount}`;
    const run = (async () => {
      try {
        const key = keyFor(signature);
        const result =
          target.kind === "reservation"
            ? await api.payReservation(target.id, key)
            : await api.payExtension(target.id, key);

        if (!mounted.current || settle(result)) return null;
        if (!result.feexpay) {
          setError("Le paiement n'a pas pu être préparé. Réessayez.");
          setPhase("error");
          return null;
        }

        prepared.current = result;
        // SDK chargé et initialisé en arrière-plan, avant le clic.
        initFeexPay(result).catch(() => undefined);
        return result;
      } catch (err) {
        if (!mounted.current) return null;
        if (!isRetryableError(err)) reset();
        if (err instanceof ApiError && err.status === 503) {
          setPhase("unavailable");
          return null;
        }
        setError(errorMessage(err, "Impossible de préparer le paiement."));
        setPhase("error");
        return null;
      } finally {
        preparing.current = null;
      }
    })();

    preparing.current = run;
    return run;
  }, [amount, initFeexPay, keyFor, reset, settle, target.id, target.kind]);

  useEffect(() => {
    mounted.current = true;
    // Un retour FeexPay est en cours de vérification : on ne prépare pas une
    // nouvelle tentative tant que la page n'a pas conclu.
    if (!disabled && !suspended) void prepare();
    return () => {
      mounted.current = false;
      stopPolling();
    };
    // Une préparation par cible : pas à chaque rendu.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [disabled, suspended, target.kind, target.id]);

  /** Ouvre la fenêtre FeexPay dès que le SDK a validé la boutique, puis la pré-remplit. */
  const openFeexPay = async (result: PaymentResult) => {
    const owner = `${containerId}:${result.payment.id}`;
    const sdk =
      feexpayReady.current && feexpayOwner === owner
        ? await feexpayReady.current
        : await initFeexPay(result);

    savePendingFeexPay({ paymentId: result.payment.id });

    // Le SDK carte n'envoie pas notre référence : le correcteur de requête
    // l'ajoute à `callback_info` pour que le webhook retrouve le paiement.
    setFeexPayCardReference(result.feexpay?.custom_id ?? null);

    const until = Date.now() + OPEN_TIMEOUT_MS;

    while (Date.now() < until) {
      sdk.showPaymentModal();
      if (document.querySelector(".feexpay-payment-overlay.active")) {
        if (result.feexpay) prefillFeexPayModal(result.feexpay.customer);
        return;
      }
      if (document.getElementById(containerId)?.querySelector(".feexpay-error-message")) {
        throw new Error(
          "FeexPay refuse les identifiants de la boutique : vérifiez l'identifiant, la clé et le mode (SANDBOX ou LIVE)."
        );
      }
      await sleep(250);
    }

    throw new Error("La fenêtre de paiement FeexPay ne répond pas. Réessayez dans un instant.");
  };

  /** Clic sur « Payer » : ouverture de la fenêtre FeexPay. */
  const handlePayClick = async () => {
    if (phase === "opening" || phase === "verifying") return;
    setError("");
    setPhase("opening");

    try {
      const result = prepared.current ?? (await prepare());
      if (!result?.feexpay || !mounted.current) return;
      await openFeexPay(result);
      if (mounted.current && phaseRef.current === "opening") setPhase("idle");
    } catch (err) {
      if (!mounted.current) return;
      setError(errorMessage(err, "Impossible d'ouvrir la fenêtre de paiement."));
      setPhase("error");
    }
  };

  /** Nouvel essai après un échec : nouvelle tentative de paiement. */
  const handleRetry = () => {
    reset();
    prepared.current = null;
    feexpayReady.current = null;
    setPhase("idle");
    void handlePayClick();
  };

  if (suspended) {
    return (
      <div className="space-y-3 rounded-2xl border border-gold/20 bg-white/5 p-5 text-sm text-cream/75">
        <p className="flex items-center gap-3">
          <Spinner />
          Vérification de votre paiement…
        </p>
        {onRetryVerification && (
          <>
            <p className="text-cream/60">
              Le paiement n&apos;est pas encore confirmé. S&apos;il est validé de votre côté
              (téléphone), vérifiez à nouveau dans un instant.
            </p>
            <button
              type="button"
              onClick={onRetryVerification}
              className="inline-flex items-center gap-2 rounded-full border border-gold/30 px-5 py-2.5 text-xs font-semibold text-cream/80 hover:border-gold/60"
            >
              <RefreshCw size={14} /> Vérifier à nouveau
            </button>
          </>
        )}
      </div>
    );
  }

  if (disabled) {
    return (
      <div className="rounded-2xl border border-gold/20 bg-white/5 p-4 text-sm text-cream/70">
        {disabledReason || "Le paiement n'est pas disponible pour le moment."}
      </div>
    );
  }

  if (phase === "unavailable") {
    return (
      <div className="rounded-2xl border border-gold/25 bg-gold/10 p-4 text-sm leading-6 text-cream/80">
        Paiement en ligne bientôt disponible. Votre séjour reste réservé jusqu&apos;à
        l&apos;échéance indiquée ; contactez-nous si besoin.
      </div>
    );
  }

  if (phase === "success") {
    return (
      <div className="space-y-4 rounded-2xl border border-olive/40 bg-olive/10 p-5">
        <p className="flex items-center gap-2 text-sm font-semibold text-olive-light">
          <CheckCircle2 size={18} /> Paiement confirmé.
        </p>
        {voucher && (
          <VoucherButton
            voucherId={voucher.id}
            label={`Télécharger le Bon de Séjour ${voucher.number}`}
          />
        )}
      </div>
    );
  }

  const busy = phase === "opening" || phase === "verifying";
  const buttonLabel = phase === "opening" ? "Ouverture du paiement…" : "Vérification du paiement…";

  return (
    <div className="space-y-4 rounded-2xl border border-gold/20 bg-white/5 p-5">
      <div className="flex items-baseline justify-between gap-4">
        <p className="text-sm text-cream/70">Montant à régler</p>
        <p className="font-display text-2xl font-semibold text-gold-light">
          {formatCurrency(amount)}
        </p>
      </div>

      <button
        type="button"
        onClick={() => void handlePayClick()}
        disabled={busy}
        aria-busy={busy}
        className={cn(
          "flex w-full items-center justify-center gap-3 rounded-full bg-gradient-to-br from-gold-light to-gold font-bold uppercase tracking-[0.2em] text-night shadow-lg shadow-gold/20 transition-all duration-300 ease-out",
          "hover:brightness-105 disabled:cursor-not-allowed",
          busy ? "scale-[1.04] py-5 text-sm" : "py-4 text-xs",
          phase === "failed" || phase === "error" || phase === "waiting" ? "hidden" : ""
        )}
      >
        {busy ? (
          <>
            <Spinner />
            {buttonLabel}
          </>
        ) : (
          <>Payer {formatCurrency(amount)}</>
        )}
      </button>

      {/* Conteneur du SDK FeexPay (message d'erreur de boutique éventuel). */}
      <div id={containerId} className="hidden" aria-hidden />

      <p className="flex items-start gap-2 text-xs leading-5 text-cream/55">
        <Lock size={14} className="mt-0.5 shrink-0" />
        Paiement sécurisé par FeexPay : Mobile Money ou carte bancaire.
      </p>

      {phase === "waiting" && payment && (
        <div className="space-y-3 text-sm text-cream/70">
          <p>
            Le paiement n&apos;est pas encore confirmé. S&apos;il est validé de votre côté
            (téléphone), vérifiez à nouveau dans un instant.
          </p>
          <button
            type="button"
            onClick={() => void verify(payment.id)}
            className="inline-flex items-center gap-2 rounded-full border border-gold/30 px-5 py-2.5 text-xs font-semibold text-cream/80 hover:border-gold/60"
          >
            <RefreshCw size={14} /> Vérifier à nouveau
          </button>
        </div>
      )}

      {(phase === "failed" || phase === "error") && (
        <div className="space-y-3">
          <p className="flex items-start gap-2 rounded-2xl border border-terracotta/40 bg-terracotta/15 p-4 text-xs font-semibold text-terracotta-light">
            <XCircle size={16} className="shrink-0" /> {error}
          </p>
          <button
            type="button"
            onClick={handleRetry}
            className="inline-flex items-center gap-2 rounded-full bg-gradient-to-br from-gold-light to-gold px-6 py-3 text-xs font-bold uppercase tracking-[0.2em] text-night"
          >
            <RefreshCw size={14} /> Réessayer
          </button>
        </div>
      )}
    </div>
  );
}
