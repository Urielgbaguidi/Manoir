/**
 * Checkout.js, la fenêtre de paiement officielle FedaPay (`window.FedaPay`).
 *
 * Documentation : https://docs.fedapay.com/fr/introduction/checkoutjs
 * La transaction est créée par notre serveur (montant fixé, clé secrète) : la
 * fenêtre ne reçoit que son identifiant et la clé publique.
 */

import type { FedapayCheckoutConfig } from "@/lib/api";

/** `completed` : paiement tenté (accepté ou non) ; `dismissed` : fenêtre fermée. */
export type FedaPayOutcome = "completed" | "dismissed";

interface FedaPayWidget {
  open: () => void;
  /** Identifiant de la fenêtre ajoutée à la page. */
  modalId: string;
}

interface FedaPaySdk {
  CHECKOUT_COMPLETED: string;
  DIALOG_DISMISSED: string;
  init: (options: {
    public_key: string;
    environment: "sandbox" | "live";
    transaction: { id: number };
    onComplete: (response: { reason: string }) => void;
  }) => FedaPayWidget;
}

declare global {
  interface Window {
    FedaPay?: FedaPaySdk;
  }
}

let loading: Promise<FedaPaySdk> | null = null;

/** Seul le script officiel est accepté. */
function isAllowedScriptUrl(src: string): boolean {
  try {
    return new URL(src).origin === "https://cdn.fedapay.com";
  } catch {
    return false;
  }
}

/** Charge Checkout.js une seule fois ; un échec de chargement peut être retenté. */
export function loadFedaPayCheckout(src: string): Promise<FedaPaySdk> {
  if (typeof window === "undefined") {
    return Promise.reject(new Error("Checkout FedaPay : navigateur requis."));
  }
  if (window.FedaPay) return Promise.resolve(window.FedaPay);
  if (!isAllowedScriptUrl(src)) {
    return Promise.reject(new Error("Adresse du module de paiement FedaPay refusée."));
  }
  if (loading) return loading;

  loading = new Promise<FedaPaySdk>((resolve, reject) => {
    const script = document.createElement("script");
    const fail = () => {
      loading = null;
      script.remove();
      reject(new Error("Le module de paiement FedaPay n'a pas pu être chargé. Réessayez."));
    };
    script.src = src;
    script.async = true;
    script.onload = () => (window.FedaPay ? resolve(window.FedaPay) : fail());
    script.onerror = fail;
    document.head.appendChild(script);
  });

  return loading;
}

/**
 * Ouvre la fenêtre FedaPay sur la transaction et signale sa fermeture, une
 * seule fois. Renvoie de quoi la retirer (changement de page).
 *
 * La touche Échap retire la fenêtre sans que Checkout.js prévienne : sa
 * disparition de la page est donc surveillée, et traitée comme une fermeture.
 */
export async function openFedaPayCheckout(
  config: FedapayCheckoutConfig,
  onClose: (outcome: FedaPayOutcome) => void
): Promise<() => void> {
  const sdk = await loadFedaPayCheckout(config.checkout_url);
  let finished = false;

  const finish = (outcome: FedaPayOutcome | null) => {
    if (finished) return;
    finished = true;
    observer.disconnect();
    if (outcome) onClose(outcome);
  };

  const widget = sdk.init({
    public_key: config.public_key,
    environment: config.environment,
    transaction: { id: config.transaction_id },
    onComplete: ({ reason }) => finish(reason === sdk.DIALOG_DISMISSED ? "dismissed" : "completed")
  });

  // Appelé après `onComplete` quand c'est Checkout.js qui ferme la fenêtre.
  const observer = new MutationObserver(() => {
    if (!document.getElementById(widget.modalId)) finish("dismissed");
  });

  widget.open();
  observer.observe(document.body, { childList: true });

  return () => {
    finish(null);
    document.getElementById(widget.modalId)?.remove();
  };
}
