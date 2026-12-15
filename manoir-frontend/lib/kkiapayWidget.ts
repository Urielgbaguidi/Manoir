/**
 * Widget officiel KkiaPay (`window.openKkiapayWidget`), ouvert en popup et
 * pré-rempli avec le compte du client.
 *
 * Documentation : https://docs.kkiapay.me/v1/plugin-et-sdk/sdk-javascript
 * Le widget crée la transaction ; son résultat n'est qu'un indice, le serveur
 * la relit toujours chez KkiaPay.
 */

import type { KkiapayCheckoutConfig } from "@/lib/api";
import { safeReference } from "@/lib/feexpaySdk";

/** `dismissed` : fenêtre fermée sans résultat (paiement peut-être en cours). */
export interface KkiapayResult {
  outcome: "success" | "failed" | "dismissed";
  transactionId: string | null;
}

type TransactionEvent = { transactionId?: string } | undefined;

declare global {
  interface Window {
    openKkiapayWidget?: (options: Record<string, unknown>) => void;
    closeKkiapayWidget?: () => void;
    addSuccessListener?: (listener: (event: TransactionEvent) => void) => void;
    addFailedListener?: (listener: (event: TransactionEvent) => void) => void;
    addPendingListener?: (listener: (event: TransactionEvent) => void) => void;
    addKkiapayCloseListener?: (listener: () => void) => void;
  }
}

let loading: Promise<void> | null = null;

/** Seul le script officiel est accepté. */
function isAllowedScriptUrl(src: string): boolean {
  try {
    return new URL(src).origin === "https://cdn.kkiapay.me";
  } catch {
    return false;
  }
}

/** Charge le widget une seule fois ; un échec de chargement peut être retenté. */
export function loadKkiapayWidget(src: string): Promise<void> {
  if (typeof window === "undefined") {
    return Promise.reject(new Error("Widget KkiaPay : navigateur requis."));
  }
  if (window.openKkiapayWidget) return Promise.resolve();
  if (!isAllowedScriptUrl(src)) {
    return Promise.reject(new Error("Adresse du module de paiement KkiaPay refusée."));
  }
  if (loading) return loading;

  loading = new Promise<void>((resolve, reject) => {
    const script = document.createElement("script");
    const fail = () => {
      loading = null;
      script.remove();
      reject(new Error("Le module de paiement KkiaPay n'a pas pu être chargé. Réessayez."));
    };
    script.src = src;
    script.async = true;
    script.onload = () => (window.openKkiapayWidget ? resolve() : fail());
    script.onerror = fail;
    document.head.appendChild(script);
  });

  return loading;
}

/**
 * Ouvre la fenêtre KkiaPay et signale le résultat, une seule fois. Renvoie de
 * quoi la retirer (changement de page).
 *
 * Un échec n'est signalé qu'à la fermeture : le client peut retenter dans la
 * même fenêtre, et seul le dernier essai compte.
 */
export async function openKkiapayPopup(
  config: KkiapayCheckoutConfig,
  onResult: (result: KkiapayResult) => void
): Promise<() => void> {
  await loadKkiapayWidget(config.widget_url);
  let finished = false;
  let last: KkiapayResult = { outcome: "dismissed", transactionId: null };

  const finish = (result: KkiapayResult | null) => {
    if (finished) return;
    finished = true;
    window.closeKkiapayWidget?.();
    if (result) onResult(result);
  };

  const read = (event: TransactionEvent) => safeReference(event?.transactionId);

  // Le widget ne garde qu'un écouteur par évènement : ceux-ci remplacent ceux
  // de l'ouverture précédente.
  window.addPendingListener?.((event) => {
    last = { outcome: "dismissed", transactionId: read(event) };
  });
  window.addFailedListener?.((event) => {
    last = { outcome: "failed", transactionId: read(event) ?? last.transactionId };
  });
  window.addSuccessListener?.((event) =>
    finish({ outcome: "success", transactionId: read(event) ?? last.transactionId })
  );
  window.addKkiapayCloseListener?.(() => finish(last));

  window.openKkiapayWidget?.({
    amount: config.amount,
    key: config.public_key,
    sandbox: config.sandbox,
    position: "center",
    // Notre référence : relie la transaction à ce paiement côté serveur.
    partnerId: config.reference,
    data: config.reference,
    name: config.customer.name,
    email: config.customer.email,
    ...(config.customer.phone ? { phone: config.customer.phone } : {})
  });

  return () => finish(null);
}
