/**
 * Aller et retour vers la page de paiement hébergée par le prestataire (Moneroo, FedaPay).
 *
 * Il ramène le client par une nouvelle page : sans précaution,
 * l'historique devient « réservation, prestataire, réservation ». La flèche de
 * retour du navigateur repasse alors par sa page, qui renvoie aussitôt sur le
 * site, et le message du paiement s'affiche encore. Au retour, on recule donc
 * jusqu'à la page de départ, qui affiche le résultat : la flèche mène ensuite à
 * la page d'avant, comme si le client n'était jamais parti.
 */

/** Départ vers la page de paiement, pas encore suivi d'un retour. */
const DEPARTURE_KEY = "manoir:payment-page";
/** Position de la page de départ dans l'historique. */
const ORIGIN_KEY = "manoir:payment-origin";
/** Retour à traiter par la page de départ. */
const RETURN_KEY = "manoir:payment-return";
/** Dernier retour déjà annoncé au client. */
const ANNOUNCED_KEY = "manoir:payment-announced";

/** Paramètres ajoutés à l'adresse par le site ou par le prestataire. */
const RETURN_PARAMS = [
  "payment",
  "ref",
  "payment_result",
  "id",
  "status",
  "paymentId",
  "paymentStatus"
];
/** Un retour plus ancien n'a pas été lu par la bonne page : il est oublié. */
const RETURN_MAX_AGE_MS = 60 * 1000;
/** Page de retour des prestataires. */
const RETURN_PATH = "/espace-client/reservations";
/** Temps laissé au navigateur pour reculer vers la page de départ. */
const GOING_BACK_MS = 2000;
/** Les navigateurs ne gardent que 50 pages : au-delà, la position est inconnue. */
const HISTORY_LIMIT = 50;

function read(key: string): string | null {
  try {
    return window.sessionStorage.getItem(key);
  } catch {
    return null;
  }
}

function write(key: string, value: string): void {
  try {
    window.sessionStorage.setItem(key, value);
  } catch {
    // Stockage refusé : le paiement marche, l'historique reste tel quel.
  }
}

function take(key: string): string | null {
  const value = read(key);
  try {
    window.sessionStorage.removeItem(key);
  } catch {
    // Rien à retirer.
  }
  return value;
}

let goingBackUntil = 0;

/** Temps restant (ms) avant de considérer que le navigateur n'a pas reculé. */
export function goingBackDelay(): number {
  return Math.max(0, goingBackUntil - Date.now());
}

/** Numéro du paiement ; FedaPay peut coller ses paramètres (« 25?id=4242 »). */
export function returnedPaymentId(params: URLSearchParams): number | null {
  const paymentId = Number.parseInt(params.get("payment") ?? "", 10);
  return paymentId > 0 ? paymentId : null;
}

/** Part sur la page du prestataire. `target` : séjour ou prolongation à régler. */
export function leaveForPaymentPage(target: string, paymentId: number, url: string): void {
  // Cette entrée efface les pages « suivantes » : la longueur de l'historique
  // donne alors la position exacte. La page de paiement prend ensuite sa place.
  window.history.pushState(window.history.state, "", window.location.href);
  write(DEPARTURE_KEY, `${target}:${paymentId}`);
  write(ORIGIN_KEY, String(window.history.length - 1));
  window.location.replace(url);
}

/**
 * Paiement de `target` laissé sur la page du prestataire, ou `null`. S'il est encore
 * noté quand la réservation s'affiche, le client est revenu sans passer par le
 * lien de retour (bouton « Précédent »).
 */
export function takeAbandonedPayment(target: string): number | null {
  const value = take(DEPARTURE_KEY);
  if (!value?.startsWith(`${target}:`)) return null;
  const paymentId = Number(value.slice(target.length + 1));
  return Number.isInteger(paymentId) && paymentId > 0 ? paymentId : null;
}

/**
 * Arrivée par un lien de retour. Nettoie l'adresse et met le résultat de côté,
 * sauf s'il a déjà été annoncé (page de retour rouverte par l'historique), puis
 * recule vers la page de départ. Appelé dès l'ouverture de l'espace client, avant
 * la lecture de la session, pour ne pas faire attendre le client deux fois.
 */
export function receiveReturn(): void {
  const url = new URL(window.location.href);
  const params = new URLSearchParams(url.search);
  if (!url.pathname.startsWith(RETURN_PATH) || !returnedPaymentId(params)) return;

  RETURN_PARAMS.forEach((name) => url.searchParams.delete(name));
  window.history.replaceState(window.history.state, "", url.toString());

  const justPaid = take(DEPARTURE_KEY) !== null;
  const signature = [
    returnedPaymentId(params),
    params.get("status"),
    params.get("paymentId"),
    params.get("paymentStatus"),
    params.get("payment_result"),
    params.get("ref")
  ].join(":");

  if (justPaid || read(ANNOUNCED_KEY) !== signature) {
    write(ANNOUNCED_KEY, signature);
    write(RETURN_KEY, JSON.stringify({ at: Date.now(), search: params.toString() }));
  }

  // FeexPay s'ouvre dans la page : il n'y a pas de page de départ à retrouver.
  const origin = params.has("payment_result") ? 0 : Number(read(ORIGIN_KEY));
  const steps = window.history.length - origin;
  if (!origin || steps < 1 || window.history.length >= HISTORY_LIMIT) return;
  goingBackUntil = Date.now() + GOING_BACK_MS;
  window.history.go(-steps);
}

/** Un retour de paiement attend-il d'être traité (adresse ou page de départ) ? */
export function hasPendingReturn(): boolean {
  if (typeof window === "undefined") return false;
  return (
    returnedPaymentId(new URLSearchParams(window.location.search)) !== null ||
    read(RETURN_KEY) !== null
  );
}

/** Retour à traiter, remis une seule fois. */
export function takeReturn(): URLSearchParams | null {
  try {
    const value = JSON.parse(take(RETURN_KEY) ?? "null") as { at: number; search: string } | null;
    return value && Date.now() - value.at < RETURN_MAX_AGE_MS
      ? new URLSearchParams(value.search)
      : null;
  } catch {
    return null;
  }
}
