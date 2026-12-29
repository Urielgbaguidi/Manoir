"use client";

import { CheckCircle2 } from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { useToast } from "@/context/ToastContext";
import { ApiError, api, type PaymentResult } from "@/lib/api";
import { loadFedaPayCheckout, openFedaPayCheckout } from "@/lib/fedapayCheckout";
import {
  feexPayNetwork,
  isFeexPayModalOpen,
  loadFeexPaySdk,
  prefillFeexPayModal,
  safeReference,
  savePendingFeexPay,
  setFeexPaySubmission,
  type FeexPayCallbackResponse,
  type FeexPaySdk
} from "@/lib/feexpaySdk";
import { loadKkiapayWidget, openKkiapayPopup } from "@/lib/kkiapayWidget";
import { leaveForPaymentPage, takeAbandonedPayment } from "@/lib/paymentReturn";
import { formatCurrency } from "@/lib/reservationDisplay";
import { cn } from "@/lib/utils";
import VoucherButton from "./VoucherButton";
import { errorMessage, isRetryableError, useIdempotentIntent } from "./useIdempotentIntent";

export type PayTarget = { kind: "reservation"; id: number } | { kind: "extension"; id: number };

type Phase =
  /** Bouton « Payer » prêt : affiché dès que la réservation est validée. */
  | "idle"
  /** Clic reçu : ouverture de la fenêtre de paiement. */
  | "opening"
  /** Vérification serveur répétée (le client valide sur son téléphone). */
  | "verifying"
  /** Pas encore de confirmation après le délai de vérification. */
  | "waiting"
  | "success"
  | "failed"
  /** Argent reçu trop tard : rien n'est confirmé, l'équipe rembourse. */
  | "refund"
  | "error"
  | "unavailable";

/** Vérification serveur répétée tant que le prestataire n'a pas conclu. */
const POLL_INTERVAL_MS = 4000;
const POLL_DURATION_MS = 2 * 60 * 1000;
/** Ensuite, ou quand le client n'a rien lancé : simple suivi en arrière-plan. */
const WATCH_INTERVAL_MS = 10 * 1000;
/** Écrans où le client ne fait rien : un succès peut arriver par le webhook. */
const WATCHED_PHASES: Phase[] = ["idle", "failed", "error"];
/** Délai maximal d'ouverture de la fenêtre FeexPay (validation de la boutique). */
const OPEN_TIMEOUT_MS = 15 * 1000;

/** Toasts de résultat (vert, rouge), aussi utilisés par la page de retour. */
export const PAYMENT_SUCCESS_MESSAGE = "Paiement réussi. Votre Bon de Séjour est disponible.";
/** Échec, sans détail du prestataire. */
export const PAYMENT_FAILED_MESSAGE =
  "Échec du paiement. Aucun montant n'a été validé : vous pouvez réessayer.";
/**
 * Paiement quitté sans avoir été soumis : ce n'est pas un échec, il reste en
 * attente et se reprend depuis le détail de la réservation.
 */
export const PAYMENT_ABANDONED_MESSAGE =
  "Paiement non effectué. Il reste en attente : vous pouvez le reprendre quand vous voulez.";

export const PAYMENT_DEADLINE_MESSAGE =
  "Le délai de paiement est dépassé : ce séjour ne peut plus être payé.";
/** Paiement envoyé avant l'heure limite, réponse encore attendue. */
const PAYMENT_PROCESSING_MESSAGE =
  "Votre paiement est en cours de confirmation. Vos dates restent réservées : cette page se met à jour dès que la réponse arrive.";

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

/** Page de paiement hébergée par le prestataire, ou `null` s'il ouvre une fenêtre. */
const hostedPaymentUrl = (result: PaymentResult): string | null =>
  result.moneroo?.payment_url ?? result.fedapay?.payment_url ?? null;

/**
 * Paiement d'un séjour ou d'une prolongation chez le prestataire actif
 * (PAYMENT_PROVIDER côté serveur) : page Moneroo, ou fenêtre officielle FedaPay
 * (Checkout.js), KkiaPay (widget) ou FeexPay (SDK JavaScript), pré-remplie avec
 * le compte du client.
 *
 * Le bouton « Payer » s'affiche immédiatement (le panneau n'est rendu que
 * pour une demande validée). En arrière-plan, la tentative est préparée et le
 * module chargé : au clic, la fenêtre s'ouvre sans attente.
 *
 * Le serveur vérifie toujours le résultat annoncé : rien n'est deviné côté
 * navigateur. Toast de succès ou d'échec sur la même page.
 */
export default function PaymentPanel({
  target,
  amount,
  deadline,
  processing = false,
  onCheck,
  disabled = false,
  disabledReason,
  suspended = false,
  onSuccess
}: {
  target: PayTarget;
  amount: number;
  /** Heure limite de paiement : passée, la fenêtre se ferme et le bouton disparaît. */
  deadline?: string | null;
  /** Le serveur a noté un paiement envoyé et pas encore confirmé. */
  processing?: boolean;
  /** Relit la demande, en attendant la confirmation après l'heure limite. */
  onCheck?: () => void;
  disabled?: boolean;
  disabledReason?: string;
  /** Vérification d'un retour de paiement en cours : le panneau attend. */
  suspended?: boolean;
  /** Actualise la page ; le toast de succès attend sa fin. */
  onSuccess?: (result: PaymentResult) => void | Promise<unknown>;
}) {
  const [phase, setPhase] = useState<Phase>("idle");
  const [voucher, setVoucher] = useState<PaymentResult["voucher"]>(null);
  const [refundMessage, setRefundMessage] = useState("");
  const deadlineMs = deadline ? new Date(deadline).getTime() : NaN;
  const [deadlinePassed, setDeadlinePassed] = useState(() => deadlineMs <= Date.now());
  /** Paiement parti depuis cette page : la fenêtre reste ouverte après l'heure limite. */
  const [sent, setSent] = useState(false);
  const sentRef = useRef(false);
  const confirming = deadlinePassed && (processing || sent);
  const onCheckRef = useRef(onCheck);
  onCheckRef.current = onCheck;

  const markSent = useCallback((value: boolean) => {
    sentRef.current = value;
    if (mounted.current) setSent(value);
  }, []);
  /** Dernière erreur de préparation, annoncée au clic sur « Payer ». */
  const prepareError = useRef<string | null>(null);
  /** Paiement préparé, suivi tant que la page reste ouverte. */
  const [watchedId, setWatchedId] = useState<number | null>(null);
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
  /** Retire la fenêtre FedaPay ou KkiaPay ouverte (changement de page). */
  const closePopup = useRef<(() => void) | null>(null);
  const onSuccessRef = useRef(onSuccess);
  onSuccessRef.current = onSuccess;
  const phaseRef = useRef(phase);
  phaseRef.current = phase;

  const stopPolling = () => {
    if (pollTimer.current) window.clearTimeout(pollTimer.current);
    pollTimer.current = null;
  };

  /** Oublie la tentative préparée : le prochain clic la redemande au serveur. */
  const forgetPrepared = useCallback(() => {
    prepared.current = null;
    feexpayReady.current = null;
    reset();
  }, [reset]);

  const showFailure = useCallback(() => {
    stopPolling();
    forgetPrepared();
    setPhase("failed");
    showToast(PAYMENT_FAILED_MESSAGE, "error");
  }, [forgetPrepared, showToast]);

  /** Applique la réponse du serveur ; vrai si le paiement est conclu. */
  const settle = useCallback(
    (result: PaymentResult): boolean => {
      if (!mounted.current) return true;
      if (result.payment.status === "success") {
        stopPolling();
        // La page est d'abord mise à jour (séjour, prolongation, facture) :
        // le toast n'arrive qu'une fois la vérification terminée à l'écran.
        setPhase("verifying");
        void (async () => {
          try {
            await onSuccessRef.current?.(result);
          } catch {
            // Actualisation manquée : le paiement reste confirmé.
          }
          showToast(PAYMENT_SUCCESS_MESSAGE, "success");
          if (!mounted.current) return;
          setVoucher(result.voucher);
          setPhase("success");
        })();
        return true;
      }
      if (result.payment.status === "to_refund") {
        stopPolling();
        setRefundMessage(result.message);
        setPhase("refund");
        showToast(result.message, "error");
        return true;
      }
      if (result.payment.status === "failed") {
        // Nouvel essai = nouvelle tentative de paiement.
        showFailure();
        return true;
      }
      return false;
    },
    [showFailure, showToast]
  );

  /**
   * Vérification serveur : le serveur interroge le prestataire, puis
   * revérifie tant que le paiement est en attente.
   */
  const verify = useCallback(
    async (
      paymentId: number,
      transactionId?: string | null,
      outcome?: "success" | "failed",
      network?: string
    ) => {
      stopPolling();
      setPhase("verifying");
      const until = Date.now() + POLL_DURATION_MS;

      const tick = async (announced?: string | null) => {
        try {
          const result = await api.verifyPayment(paymentId, announced, outcome, network);
          if (settle(result)) return;
        } catch (err) {
          if (!mounted.current) return;
          if (!isRetryableError(err)) {
            stopPolling();
            const message = errorMessage(err, "Le paiement n'a pas pu être vérifié.");
            setPhase("error");
            showToast(message, "error");
            return;
          }
          // Coupure ponctuelle : nouvel essai au prochain passage.
        }
        if (!mounted.current) return;
        const late = Date.now() >= until;
        if (late) setPhase("waiting");
        // FeexPay peut ne pas connaître la transaction tout de suite : la
        // référence annoncée est renvoyée à chaque vérification.
        pollTimer.current = window.setTimeout(
          () => void tick(announced),
          late ? WATCH_INTERVAL_MS : POLL_INTERVAL_MS
        );
      };

      await tick(transactionId);
    },
    [settle, showToast]
  );

  /**
   * Paiement quitté sans résultat (fenêtre fermée, retour depuis la page de
   * paiement) : une vérification, puis retour au bouton « Payer ». Seule la
   * réponse du prestataire peut dire « échec » ; sinon le paiement reste en
   * attente.
   */
  const handleDismissed = useCallback(
    async (paymentId: number, transactionId?: string | null) => {
      forgetPrepared();
      setPhase("verifying");
      try {
        const result = await api.verifyPayment(paymentId, transactionId);
        if (settle(result)) return;
      } catch {
        // Statut inconnu : le suivi ci-dessous ou le prochain clic le dira.
      }
      if (!mounted.current) return;
      setPhase("idle");
      showToast(PAYMENT_ABANDONED_MESSAGE, "info");
    },
    [forgetPrepared, settle, showToast]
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
      const network = feexPayNetwork(response);
      savePendingFeexPay({ paymentId, reference: reference ?? undefined, outcome, network });

      // Paiement conclu : retour direct avec toast, sans écran de confirmation.
      if (outcome) {
        redirectToReturn(paymentId, outcome, reference);
        return;
      }

      // Statut encore incertain (validation, en attente) : vérification serveur.
      if (!reference) return;
      void verify(paymentId, reference, outcome, network);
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

        if (!mounted.current) return null;
        // Un essai refusé reste payable : « failed » avec de quoi rouvrir la
        // fenêtre n'est pas un nouvel échec.
        const payable = Boolean(
          result.moneroo || result.fedapay || result.kkiapay || result.feexpay || result.local
        );
        if (!payable && settle(result)) return null;
        if (!payable) {
          prepareError.current = "Le paiement n'a pas pu être préparé. Réessayez.";
          setPhase("error");
          return null;
        }

        prepared.current = result;
        prepareError.current = null;
        setWatchedId(result.payment.id);
        // Module chargé en arrière-plan, avant le clic.
        if (hostedPaymentUrl(result) || result.local) {
          // Page hébergée par le prestataire, ou paiement local : rien à charger.
        } else if (result.fedapay) {
          loadFedaPayCheckout(result.fedapay.checkout_url).catch(() => undefined);
        } else if (result.kkiapay) {
          loadKkiapayWidget(result.kkiapay.widget_url).catch(() => undefined);
        } else {
          initFeexPay(result).catch(() => undefined);
        }
        return result;
      } catch (err) {
        if (!mounted.current) return null;
        if (!isRetryableError(err)) reset();
        if (err instanceof ApiError && err.status === 503) {
          setPhase("unavailable");
          return null;
        }
        prepareError.current = errorMessage(err, "Impossible de préparer le paiement.");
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
    if (!disabled && !suspended && !(deadlineMs <= Date.now())) {
      const abandoned = takeAbandonedPayment(containerId);
      if (abandoned) void handleDismissed(abandoned);
      else void prepare();
    }
    return () => {
      mounted.current = false;
      stopPolling();
      closePopup.current?.();
      closePopup.current = null;
    };
    // Une préparation par cible : pas à chaque rendu.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [disabled, suspended, target.kind, target.id]);

  // Heure limite atteinte : la fenêtre restée ouverte se ferme. Un paiement déjà
  // envoyé n'est pas perdu, le serveur en demande le résultat au prestataire.
  useEffect(() => {
    if (Number.isNaN(deadlineMs)) return;

    const closeAtDeadline = () => {
      if (Date.now() < deadlineMs) return;
      window.clearInterval(timer);
      setDeadlinePassed(true);
      // Paiement déjà parti : le client le termine, ses dates sont bloquées.
      if (sentRef.current) return;
      if (!closePopup.current && !isFeexPayModalOpen()) return;
      closePopup.current?.();
      closePopup.current = null;
      window.FeexPayButton?.hidePaymentModal?.();
      showToast(PAYMENT_DEADLINE_MESSAGE, "error");
    };
    const timer = window.setInterval(closeAtDeadline, 1000);
    closeAtDeadline();
    return () => {
      window.clearInterval(timer);
      // La page peut retirer ce panneau à la même seconde.
      closeAtDeadline();
    };
  }, [deadlineMs, showToast]);

  // Après l'heure limite, la réponse du prestataire arrive par le serveur.
  useEffect(() => {
    if (!confirming) return;
    const timer = window.setInterval(() => {
      if (!document.hidden && navigator.onLine) onCheckRef.current?.();
    }, WATCH_INTERVAL_MS);
    return () => window.clearInterval(timer);
  }, [confirming]);

  // Bouton « Précédent » depuis la page de paiement : le navigateur restaure la page
  // telle quelle, bouton occupé compris. (S'il la recharge, l'effet ci-dessus
  // s'en occupe.)
  useEffect(() => {
    const handlePageShow = (event: PageTransitionEvent) => {
      if (!event.persisted) return;
      const abandoned = takeAbandonedPayment(containerId);
      if (abandoned) {
        void handleDismissed(abandoned);
        return;
      }
      if (phaseRef.current !== "opening") return;
      forgetPrepared();
      setPhase("idle");
    };
    window.addEventListener("pageshow", handlePageShow);
    return () => window.removeEventListener("pageshow", handlePageShow);
  }, [containerId, forgetPrepared, handleDismissed]);

  /*
   * Le webhook du prestataire peut confirmer le paiement sans le client (coupure
   * réseau, téléphone validé après être revenu sur le site). La page suit donc le
   * statut enregistré par notre serveur et passe seule au succès.
   */
  useEffect(() => {
    if (!watchedId || !WATCHED_PHASES.includes(phase)) return;

    const check = async () => {
      // Fenêtre de paiement ouverte : c'est elle qui annonce le résultat.
      if (document.hidden || closePopup.current || isFeexPayModalOpen()) return;
      try {
        const result = await api.getPaymentStatus(watchedId);
        if (
          WATCHED_PHASES.includes(phaseRef.current) &&
          (result.payment.status === "success" || result.payment.status === "to_refund")
        ) {
          settle(result);
        }
      } catch {
        // Nouvel essai au prochain passage.
      }
    };
    const handleVisible = () => void check();

    const timer = window.setInterval(check, WATCH_INTERVAL_MS);
    document.addEventListener("visibilitychange", handleVisible);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener("visibilitychange", handleVisible);
    };
  }, [watchedId, phase, settle]);

  // Connexion revenue : le serveur relit le paiement chez le prestataire, puis
  // repropose le même s'il n'est pas réglé.
  useEffect(() => {
    if (disabled || suspended) return;
    const handleOnline = () => {
      if (!WATCHED_PHASES.includes(phaseRef.current) || closePopup.current) return;
      forgetPrepared();
      setPhase("idle");
      void prepare();
    };
    window.addEventListener("online", handleOnline);
    return () => window.removeEventListener("online", handleOnline);
  }, [disabled, suspended, forgetPrepared, prepare]);

  /** Ouvre la fenêtre FeexPay dès que le SDK a validé la boutique, puis la pré-remplit. */
  const openFeexPay = async (result: PaymentResult) => {
    const owner = `${containerId}:${result.payment.id}`;
    const sdk =
      feexpayReady.current && feexpayOwner === owner
        ? await feexpayReady.current
        : await initFeexPay(result);

    savePendingFeexPay({ paymentId: result.payment.id });

    const paymentId = result.payment.id;
    setFeexPaySubmission({
      relay: (path, body) => api.relayFeexPay(paymentId, path, body),
      onSend: async () => {
        try {
          await api.submitPayment(paymentId);
        } catch (err) {
          if (isRetryableError(err)) throw err;
          // Refusé par le serveur (délai dépassé) : rien ne part, la fenêtre se
          // ferme. Sans réponse, le SDK n'affiche pas son écran d'échec.
          window.FeexPayButton?.hidePaymentModal?.();
          forgetPrepared();
          showToast(errorMessage(err, PAYMENT_DEADLINE_MESSAGE), "error");
          onCheckRef.current?.();
          await new Promise<never>(() => undefined);
        }
        markSent(true);
        // Une tentative envoyée ne sert qu'une fois : la suivante aura sa référence.
        forgetPrepared();
      },
      onAnswer: async (reference) => {
        if (reference) {
          await api.verifyPayment(paymentId, reference);
          return;
        }
        await api.cancelPaymentSubmission(paymentId);
        markSent(false);
      }
    });

    const until = Date.now() + OPEN_TIMEOUT_MS;

    // Le SDK n'ouvre la fenêtre qu'après avoir validé la boutique : on
    // s'arrête au premier affichage (le client doit pouvoir la fermer).
    while (Date.now() < until) {
      sdk.showPaymentModal();
      if (isFeexPayModalOpen()) {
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

  /** Part sur la page de paiement du prestataire, qui ramène sur la réservation. */
  const openHostedPage = async (result: PaymentResult, url: string) => {
    leaveForPaymentPage(containerId, result.payment.id, url);
    // Le bouton reste occupé le temps de quitter la page.
    await sleep(OPEN_TIMEOUT_MS);
  };

  /** Ouvre la fenêtre FedaPay sur la transaction créée par le serveur. */
  const openFedaPay = async (result: PaymentResult) => {
    if (!result.fedapay) return;
    const paymentId = result.payment.id;
    const close = await openFedaPayCheckout(result.fedapay, (outcome) => {
      closePopup.current = null;
      if (!mounted.current) return;
      if (outcome === "dismissed") {
        void handleDismissed(paymentId);
        return;
      }
      // Même un résultat « réussi » est relu par le serveur chez FedaPay.
      forgetPrepared();
      void verify(paymentId);
    });
    // Page quittée pendant le chargement du module : rien ne doit rester ouvert.
    if (mounted.current) closePopup.current = close;
    else close();
  };

  /** Ouvre le widget KkiaPay, qui crée la transaction. */
  const openKkiapay = async (result: PaymentResult) => {
    if (!result.kkiapay) return;
    const paymentId = result.payment.id;
    const close = await openKkiapayPopup(result.kkiapay, ({ outcome, transactionId }) => {
      closePopup.current = null;
      if (!mounted.current) return;
      if (outcome === "dismissed" || !transactionId) {
        void handleDismissed(paymentId, transactionId);
        return;
      }
      // Même un résultat « réussi » est relu par le serveur chez KkiaPay.
      forgetPrepared();
      void verify(paymentId, transactionId);
    });
    if (mounted.current) closePopup.current = close;
    else close();
  };

  /** Clic sur « Payer » : ouverture de la fenêtre du prestataire. */
  const handlePayClick = async () => {
    if (phase === "opening" || phase === "verifying" || deadlinePassed) return;
    setPhase("opening");

    try {
      const result = prepared.current ?? (await prepare());
      if (!mounted.current) return;
      if (!result) {
        // Préparation impossible : le bouton reste, l'erreur passe par un toast.
        if (prepareError.current) {
          showToast(prepareError.current, "error");
          setPhase("idle");
        }
        return;
      }
      // Ces prestataires ne disent pas quand le client valide : le paiement est
      // considéré comme lancé dès l'ouverture de leur page.
      if (!result.feexpay) {
        await api.submitPayment(result.payment.id);
        markSent(true);
      }
      const paymentUrl = hostedPaymentUrl(result);
      if (result.local) {
        forgetPrepared();
        await verify(result.payment.id);
      } else if (paymentUrl) await openHostedPage(result, paymentUrl);
      else if (result.fedapay) await openFedaPay(result);
      else if (result.kkiapay) await openKkiapay(result);
      else await openFeexPay(result);
      if (mounted.current && phaseRef.current === "opening") setPhase("idle");
    } catch (err) {
      if (!mounted.current) return;
      // Bouton « Payer » simple : l'erreur passe par un toast, le clic suivant réessaie.
      forgetPrepared();
      window.FeexPayButton?.hidePaymentModal?.();
      setPhase("idle");
      showToast(errorMessage(err, "Impossible d'ouvrir la fenêtre de paiement."), "error");
    }
  };

  if (suspended) {
    return (
      <div className="space-y-3 rounded-2xl border border-gold/20 bg-white/5 p-5 text-sm text-cream/75">
        <p className="flex items-center gap-3">
          <Spinner />
          Vérification de votre paiement…
        </p>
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
      <div className="rounded-2xl border border-gold/15 bg-white/5 p-4 text-sm leading-6 text-cream/80">
        Paiement en ligne bientôt disponible. Votre séjour reste réservé jusqu&apos;à
        l&apos;échéance indiquée ; contactez-nous si besoin.
      </div>
    );
  }

  if (phase === "success") {
    return (
      <div className="space-y-4 rounded-2xl border border-gold/15 bg-white/5 p-5">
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

  if (confirming && phase !== "refund") {
    return (
      <p className="flex items-center gap-3 rounded-2xl border border-gold/20 bg-white/5 p-5 text-sm leading-6 text-cream/75">
        <Spinner className="shrink-0" />
        {PAYMENT_PROCESSING_MESSAGE}
      </p>
    );
  }

  if (phase === "refund" || (deadlinePassed && phase !== "verifying" && phase !== "waiting")) {
    return (
      <div className="rounded-2xl border border-gold/15 bg-white/5 p-4 text-sm leading-6 text-cream/80">
        {phase === "refund" ? refundMessage : PAYMENT_DEADLINE_MESSAGE}
      </div>
    );
  }

  const busy = phase === "opening" || phase === "verifying";
  const buttonLabel = phase === "opening" ? "Ouverture du paiement…" : "Vérification du paiement…";

  return (
    <div className="space-y-4 rounded-2xl border border-gold/20 bg-white/5 p-5">
      <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <p className="text-sm text-cream/70">Montant à régler</p>
        <p className="whitespace-nowrap font-display text-2xl font-semibold text-gold-light">
          {formatCurrency(amount)}
        </p>
      </div>

      <button
        type="button"
        onClick={() => void handlePayClick()}
        disabled={busy}
        aria-busy={busy}
        className={cn(
          "flex w-full items-center justify-center gap-3 rounded-full bg-gold font-bold text-night transition-[transform,filter] duration-300 ease-out",
          "hover:brightness-105 disabled:cursor-not-allowed",
          busy ? "scale-[1.04] py-5 text-sm" : "py-4 text-xs",
          phase === "waiting" ? "hidden" : ""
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

      {phase === "waiting" && (
        <p className="text-sm text-cream/70">
          Votre paiement n&apos;est pas encore confirmé. Cette page se met à jour dès qu&apos;il
          l&apos;est.
        </p>
      )}
    </div>
  );
}
