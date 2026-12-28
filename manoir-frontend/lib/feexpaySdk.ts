/**
 * SDK JavaScript officiel FeexPay (`window.FeexPayButton`) : chargement et
 * pré-remplissage de sa fenêtre avec le compte du client.
 *
 * Documentation : https://docs.feexpay.me/?section=javascript-sdk&version=v2
 * L'adresse du script vient de l'API : script officiel en LIVE, copie
 * sandbox servie par le site en SANDBOX.
 */

import type { FeexpayCheckoutConfig } from "@/lib/api";

export type FeexPayStatus = "SUCCESSFUL" | "SUCCESS" | "FAILED" | "PENDING" | string;

export interface FeexPayCallbackResponse {
  reference: string | null;
  status: FeexPayStatus;
  transaction_id?: string | null;
  /** Réseau utilisé : MTN, MOOV, CELTIIS, BMO… */
  reseau?: string;
  message?: string;
}

export interface FeexPayInitOptions {
  id: string;
  amount: number;
  token: string;
  mode: "SANDBOX" | "LIVE";
  currency?: string;
  custom_id?: string;
  description?: string;
  callback_info?: Record<string, string>;
  callback?: (response: FeexPayCallbackResponse) => void;
  callback_url?: string;
  error_callback_url?: string;
  custom_button?: boolean;
  id_custom_button?: string;
  case?: string;
  fields_to_hide?: string[];
}

export interface FeexPaySdk {
  init: (containerId: string, options: FeexPayInitOptions) => void;
  showPaymentModal: () => void;
  hidePaymentModal?: () => void;
  hideResultModal?: () => void;
}

declare global {
  interface Window {
    FeexPayButton?: FeexPaySdk;
  }
}

const loading = new Map<string, Promise<FeexPaySdk>>();

/** Paiement ouvert dans la fenêtre, prévenu quand le client l'envoie. */
export interface FeexPaySubmission {
  /**
   * Transmet l'appel du SDK par notre serveur, qui y ajoute la clé API. Sans
   * `body`, simple lecture.
   */
  relay: (path: string, body?: BodyInit | null) => Promise<Response>;
  /** Avant l'envoi : bloque les dates. Un échec empêche la demande de partir. */
  onSend: () => Promise<unknown>;
  /** FeexPay a répondu : référence de la transaction, ou null si rien n'a été créé. */
  onAnswer: (reference: string | null) => Promise<unknown>;
}

let submission: FeexPaySubmission | null = null;
let fetchPatched = false;

/** FeexPay attend au plus ce délai que notre serveur note la référence. */
const ANSWER_TIMEOUT_MS = 4000;

export function setFeexPaySubmission(current: FeexPaySubmission | null): void {
  submission = current;
}

/** Envois du SDK (fin d'adresse FeexPay) et opération du relais correspondante. */
const RELAYED_OPERATIONS: Record<string, string> = {
  integration: "mobile",
  init: "card",
  bmo: "bmo",
  "bmo/confirm": "bmo-confirm",
  "bmo/cancel": "bmo-cancel"
};

/** Chemin d'un appel du SDK à l'API FeexPay, ou null pour toute autre adresse. */
function feexPayPath(url: string): string | null {
  try {
    const { hostname, pathname } = new URL(url, window.location.href);
    return hostname === "feexpay.me" || hostname.endsWith(".feexpay.me") ? pathname : null;
  } catch {
    return null;
  }
}

/** Moyen de paiement non proposé par le Manoir (banques du Nigeria, en nairas). */
function refusedPayment(): Response {
  return new Response(
    JSON.stringify({ message: "Ce moyen de paiement n'est pas accepté par le Manoir." }),
    { status: 422, headers: { "Content-Type": "application/json" } }
  );
}

/** Référence de la transaction créée ; undefined si la réponse ne permet pas de conclure. */
async function answeredReference(response: Response): Promise<string | null | undefined> {
  // Panne côté FeexPay : la transaction a pu être créée malgré tout.
  if (response.status >= 500) return undefined;
  try {
    const data = (await response.clone().json()) as Record<string, unknown>;
    return safeReference(data.reference) ?? safeReference(data.order_id);
  } catch {
    return undefined;
  }
}

/**
 * Les appels du SDK qui exigent la clé API passent par notre serveur : la clé
 * n'arrive jamais dans le navigateur.
 *
 * Le SDK n'annonce un paiement qu'une fois terminé. Ses envois sont donc suivis
 * à la source : le serveur bloque les dates AVANT que la demande parte, puis
 * connaît la transaction dès sa création. Une connexion coupée ensuite ne
 * l'empêche pas de demander à FeexPay si l'argent est passé.
 */
function relayFeexPayRequests(): void {
  if (fetchPatched || typeof window === "undefined") return;
  fetchPatched = true;

  const originalFetch = window.fetch.bind(window);

  window.fetch = async (input: RequestInfo | URL, init?: RequestInit) => {
    const url =
      typeof input === "string" ? input : input instanceof URL ? input.toString() : input.url;
    const path = feexPayPath(url);
    const current = submission;
    if (!path || !current) return originalFetch(input, init);

    const watched = path.split("/single/status/")[1];
    if (watched) return current.relay(`status/${watched}`);

    const sent = path.split("/requesttopay/")[1];
    if (!sent || init?.method?.toUpperCase() !== "POST") return originalFetch(input, init);

    const operation = RELAYED_OPERATIONS[sent];
    if (!operation) return refusedPayment();

    await current.onSend();
    const response = await current.relay(operation, init.body ?? "{}");
    const reference = await answeredReference(response);
    if (reference !== undefined) {
      // La carte quitte la page dès la réponse : la référence est notée avant.
      await Promise.race([
        current.onAnswer(reference).catch(() => undefined),
        new Promise((resolve) => window.setTimeout(resolve, ANSWER_TIMEOUT_MS))
      ]);
    }
    return response;
  };
}

/** Script FeexPay officiel (https://*.feexpay.me) ou copie servie par le site. */
function isAllowedSdkUrl(src: string): boolean {
  if (src.startsWith("/feexpay-sdk/")) return true;
  try {
    const url = new URL(src);
    return (
      url.protocol === "https:" &&
      (url.hostname === "feexpay.me" || url.hostname.endsWith(".feexpay.me"))
    );
  } catch {
    return false;
  }
}

/** Charge le SDK une seule fois par adresse. */
export function loadFeexPaySdk(src: string): Promise<FeexPaySdk> {
  if (typeof window === "undefined")
    return Promise.reject(new Error("SDK FeexPay : navigateur requis."));
  relayFeexPayRequests();
  if (!isAllowedSdkUrl(src)) return Promise.reject(new Error("Adresse du SDK FeexPay refusée."));
  if (window.FeexPayButton) return Promise.resolve(window.FeexPayButton);

  const pending = loading.get(src);
  if (pending) return pending;

  const promise = new Promise<FeexPaySdk>((resolve, reject) => {
    const script = document.createElement("script");
    script.src = src;
    script.async = true;
    script.onload = () =>
      window.FeexPayButton
        ? resolve(window.FeexPayButton)
        : reject(new Error("SDK FeexPay chargé mais indisponible."));
    script.onerror = () => {
      loading.delete(src);
      script.remove();
      reject(new Error("Le module de paiement FeexPay n'a pas pu être chargé."));
    };
    document.head.appendChild(script);
  });

  loading.set(src, promise);
  return promise;
}

function field(id: string): HTMLInputElement | HTMLSelectElement | null {
  return document.getElementById(id) as HTMLInputElement | HTMLSelectElement | null;
}

/** Valeur posée comme si le client l'avait saisie (le SDK la relit au paiement). */
function fill(element: HTMLInputElement | HTMLSelectElement | null, value: string): void {
  if (!element || !value) return;
  element.value = value;
  element.dispatchEvent(new Event("input", { bubbles: true }));
  element.dispatchEvent(new Event("change", { bubbles: true }));
}

const HIDDEN_FIELDS_STYLE_ID = "manoir-feexpay-hidden-fields";

/**
 * Masque les informations personnelles déjà connues du compte (nom, prénom,
 * e-mail) et l'adresse de facturation facultative, **sans retirer leurs
 * valeurs** : le SDK continue de les lire dans les champs et de les envoyer à
 * l'API. Seul le numéro reste demandé.
 *
 * `!important` résiste aux changements d'onglet du SDK, qui réaffiche la
 * section « Informations personnelles » du Mobile Money.
 */
function hideKnownCustomerFields(): void {
  if (document.getElementById(HIDDEN_FIELDS_STYLE_ID)) return;

  const style = document.createElement("style");
  style.id = HIDDEN_FIELDS_STYLE_ID;
  style.textContent = `
    #feexpay-personal-info,
    #feexpay-name-input,
    #feexpay-email-input,
    .fp-grid-2:has(#feexpay-firstname-input),
    #feexpay-firstname-input,
    #feexpay-lastname-input,
    #feexpay-card-email-input,
    #feexpay-card-adress-input,
    .fp-grid-2:has(#feexpay-card-city-input),
    #feexpay-card-city-input,
    #feexpay-card-zip-input { display: none !important; }
  `;
  document.head.appendChild(style);
}

/** Fenêtre de paiement FeexPay ouverte à l'écran. */
export function isFeexPayModalOpen(): boolean {
  if (typeof document === "undefined") return false;
  const overlay = document
    .getElementById("feexpay-close-btn")
    ?.closest(".feexpay-modal-overlay, .feexpay-payment-overlay");
  return Boolean(
    overlay?.classList.contains("active") ||
    document.querySelector(".feexpay-payment-overlay.active")
  );
}

/**
 * Pré-remplit la fenêtre FeexPay ouverte avec le compte du client (API) :
 *
 * - Mobile Money : nom et e-mail du compte, masqués ; seul le numéro (pré-rempli,
 *   modifiable) est demandé ;
 * - Carte : prénom, nom et e-mail du compte, masqués ; téléphone pré-rempli ;
 *   adresse masquée. Le client ne choisit que le réseau de sa carte et son
 *   pays, puis saisit sa carte sur la page sécurisée.
 *
 * Le design de la fenêtre FeexPay n'est pas modifié.
 */
export function prefillFeexPayModal(customer: FeexpayCheckoutConfig["customer"]): void {
  // Nom, prénom et e-mail sont connus : on les remplit puis on les masque.
  // Les champs restent dans le DOM, donc le SDK les envoie toujours à l'API.
  hideKnownCustomerFields();

  // Nigeria : débit bancaire en nairas, refusé par le serveur.
  document.querySelector('#feexpay-country-select option[value="Nigeria"]')?.remove();

  const fullName = [customer.first_name, customer.last_name]
    .filter(Boolean)
    .join(" ")
    .toUpperCase();

  // Mobile Money : informations personnelles du compte.
  const name = field("feexpay-name-input");
  const email = field("feexpay-email-input");
  fill(name, fullName);
  fill(email, customer.email);
  for (const input of [name, email]) {
    if (input instanceof HTMLInputElement && input.value) input.readOnly = true;
  }

  // Numéro Mobile Money (sans indicatif) : pré-rempli, modifiable.
  fill(
    document.querySelector<HTMLInputElement>('#feexpay-country-code + input[type="tel"]'),
    customer.phone
  );
  fill(field("feexpay-wallet-phone-input"), customer.phone);

  // Carte : prénom, nom et e-mail depuis le compte, puis masqués (valeurs conservées).
  const firstName = field("feexpay-firstname-input");
  const lastName = field("feexpay-lastname-input");
  const cardEmail = field("feexpay-card-email-input");
  fill(firstName, (customer.first_name || fullName).toUpperCase());
  fill(lastName, (customer.last_name || customer.first_name).toUpperCase());
  fill(cardEmail, customer.email);
  fill(field("feexpay-card-phone-input"), customer.phone ? `+229 ${customer.phone}` : "");

  // Carte : seul le pays reste dans l'adresse (Bénin par défaut).
  const country = field("feexpay-card-country-input");
  if (country && !country.value) fill(country, "BJ");
}

/** Paiement FeexPay en cours (relu par la page de retour après redirection). */
export const FEEXPAY_PENDING_KEY = "manoir:feexpay:payment";

export interface FeexPayPending {
  paymentId: number;
  reference?: string;
  outcome?: "success" | "failed";
  /** Réseau renvoyé par FeexPay, enregistré avec le paiement. */
  network?: string;
}

export function savePendingFeexPay(pending: FeexPayPending): void {
  try {
    sessionStorage.setItem(FEEXPAY_PENDING_KEY, JSON.stringify(pending));
  } catch {
    // Stockage indisponible : la page de retour s'appuiera sur l'URL.
  }
}

export function readPendingFeexPay(): FeexPayPending | null {
  try {
    const raw = sessionStorage.getItem(FEEXPAY_PENDING_KEY);
    const value = raw ? (JSON.parse(raw) as Partial<FeexPayPending>) : null;
    return value && Number.isInteger(value.paymentId) ? (value as FeexPayPending) : null;
  } catch {
    return null;
  }
}

export function clearPendingFeexPay(): void {
  try {
    sessionStorage.removeItem(FEEXPAY_PENDING_KEY);
  } catch {
    // Rien à nettoyer.
  }
}

/**
 * Réseau renvoyé par la fenêtre FeexPay. Sur l'onglet carte, le SDK renvoie
 * quand même le réseau Mobile Money présélectionné : l'onglet actif tranche.
 */
export function feexPayNetwork(response: FeexPayCallbackResponse): string | undefined {
  const active = document.querySelector<HTMLElement>(".feexpay-method-btn.active");
  if (active?.dataset.method === "card") return "CARD";
  return typeof response.reseau === "string" && response.reseau
    ? response.reseau.slice(0, 40)
    : undefined;
}

/** Référence FeexPay renvoyée par le SDK (simple indice, vérifié par le serveur). */
export function safeReference(value: unknown): string | null {
  return typeof value === "string" && /^[A-Za-z0-9_-]{1,100}$/.test(value) ? value : null;
}
