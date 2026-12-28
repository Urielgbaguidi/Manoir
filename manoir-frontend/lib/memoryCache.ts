/**
 * Données déjà chargées, gardées le temps de la visite : une page revue
 * s'affiche aussitôt, puis se met à jour dès que le serveur répond.
 *
 * Mémoire vive seulement, jamais dans le stockage du navigateur. Tout est
 * effacé à la déconnexion et à chaque modification envoyée au serveur (voir
 * `ApiClient`), pour ne pas réafficher un état dépassé.
 */

/** Au-delà, on préfère montrer un chargement que des données trop anciennes. */
const MAX_AGE_MS = 5 * 60_000;

/** Réservations du client, partagées entre les pages de son espace. */
export const MY_RESERVATIONS = "mes-reservations";

const entries = new Map<string, { savedAt: number; data: unknown }>();
let generation = 0;

/** Données gardées sous cette clé, si elles sont assez récentes. */
export function recall<T>(key: string): T | undefined {
  const entry = entries.get(key);
  if (!entry || Date.now() - entry.savedAt > MAX_AGE_MS) return undefined;
  return entry.data as T;
}

/** Données gardées si elles existent, sinon celles du serveur, alors gardées. */
export async function remember<T>(key: string, fetcher: () => Promise<T>): Promise<T> {
  const kept = recall<T>(key);
  if (kept !== undefined) return kept;

  const startedAt = generation;
  const data = await fetcher();
  if (startedAt === generation) entries.set(key, { savedAt: Date.now(), data });
  return data;
}

export function forgetAll(): void {
  generation += 1;
  entries.clear();
}

/**
 * Montre d'abord les données gardées (`fresh` à false), puis celles du serveur
 * (`fresh` à true). Une réponse partie avant une modification ou une
 * déconnexion n'est pas gardée.
 */
export async function loadWithMemory<T>(
  key: string,
  fetcher: () => Promise<T>,
  show: (data: T, fresh: boolean) => void
): Promise<void> {
  const kept = recall<T>(key);
  if (kept !== undefined) show(kept, false);

  const startedAt = generation;
  try {
    const data = await fetcher();
    if (startedAt === generation) entries.set(key, { savedAt: Date.now(), data });
    show(data, true);
  } catch (error) {
    entries.delete(key);
    throw error;
  }
}
