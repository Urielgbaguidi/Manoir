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

/** Référence interne du paiement en cours, lue par le correcteur de requête carte. */
let cardCallbackReference: string | null = null;
let cardInitFetchPatched = false;

/**
 * Le SDK carte n'envoie ni `custom_id` ni `callback_info` à l'API FeexPay.
 * On les ajoute à la requête d'initialisation pour que le webhook puisse
 * relier la transaction au paiement, même si le client n'est pas encore
 * revenu sur le site.
 */
export function setFeexPayCardReference(reference: string | null): void {
  cardCallbackReference = reference;
}

function patchCardInitRequest(): void {
  if (cardInitFetchPatched || typeof window === "undefined") return;
  cardInitFetchPatched = true;

  const originalFetch = window.fetch.bind(window);

  window.fetch = (input: RequestInfo | URL, init?: RequestInit) => {
    const url =
      typeof input === "string" ? input : input instanceof URL ? input.toString() : input.url;

    if (
      cardCallbackReference &&
      url.includes("/api/transactions/public/requesttopay/init") &&
      init?.body
    ) {
      try {
        const body = JSON.parse(String(init.body)) as Record<string, unknown>;
        body.callback_info = body.callback_info ?? {
          manoir_payment: cardCallbackReference
        };
        body.custom_id = body.custom_id ?? cardCallbackReference;
        init = { ...init, body: JSON.stringify(body) };
      } catch {
        // Corps non JSON : requête laissée intacte.
      }
    }

    return originalFetch(input, init);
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
  patchCardInitRequest();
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

function hide(element: Element | null | undefined): void {
  if (element instanceof HTMLElement) element.style.display = "none";
}

const HIDDEN_FIELDS_STYLE_ID = "manoir-feexpay-hidden-fields";

/**
 * Masque les informations personnelles déjà connues du compte (nom, prénom,
 * e-mail) **sans retirer leurs valeurs** : le SDK continue de les lire dans les
 * champs et de les envoyer à l'API.
 *
 * `!important` résiste aux changements d'onglet du SDK, qui réaffiche la
 * section « Informations personnelles » du Mobile Money.
 */
function hideKnownCustomerFields(): void {
  if (document.getElementById(HIDDEN_FIELDS_STYLE_ID)) return;

  const style = document.createElement("style");
  style.id = HIDDEN_FIELDS_STYLE_ID;
  style.textContent = `
    #feexpay-personal-info { display: none !important; }
    .fx-group:has(#feexpay-firstname-input) label.fx-field:has(#feexpay-firstname-input),
    .fx-group:has(#feexpay-firstname-input) label.fx-field:has(#feexpay-lastname-input),
    .fx-group:has(#feexpay-firstname-input) label.fx-field:has(#feexpay-card-email-input) {
      display: none !important;
    }
  `;
  document.head.appendChild(style);
}

/**
 * Pré-remplit la fenêtre FeexPay ouverte avec le compte du client (API) :
 *
 * - Mobile Money : nom et e-mail du compte (non modifiables), numéro du
 *   compte pré-rempli et modifiable ;
 * - Carte : prénom, nom et e-mail remplis depuis le compte et masqués ;
 *   téléphone pré-rempli ; adresse masquée. Le client ne choisit que le réseau
 *   de sa carte et son pays, puis saisit sa carte sur la page sécurisée.
 *
 * Le design de la fenêtre FeexPay n'est pas modifié.
 */
export function prefillFeexPayModal(customer: FeexpayCheckoutConfig["customer"]): void {
  // Nom, prénom et e-mail sont connus : on les remplit puis on les masque.
  // Les champs restent dans le DOM, donc le SDK les envoie toujours à l'API.
  hideKnownCustomerFields();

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
  hide(firstName?.closest("label"));
  hide(lastName?.closest("label"));
  hide(cardEmail?.closest("label"));

  // Carte : seul le pays reste demandé (Bénin par défaut).
  const country = field("feexpay-card-country-input");
  if (country && !country.value) fill(country, "BJ");
  for (const id of [
    "feexpay-card-adress-input",
    "feexpay-card-city-input",
    "feexpay-card-zip-input"
  ]) {
    hide(field(id)?.closest("label"));
  }
  hide(country?.closest(".fx-group")?.querySelector(".fx-group-title"));
}

/** Paiement FeexPay en cours (relu par la page de retour après redirection). */
export const FEEXPAY_PENDING_KEY = "manoir:feexpay:payment";

export interface FeexPayPending {
  paymentId: number;
  reference?: string;
  outcome?: "success" | "failed";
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

/** Référence FeexPay renvoyée par le SDK (simple indice, vérifié par le serveur). */
export function safeReference(value: unknown): string | null {
  return typeof value === "string" && /^[A-Za-z0-9_-]{1,100}$/.test(value) ? value : null;
}
