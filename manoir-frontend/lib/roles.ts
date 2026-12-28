import type { User } from "@/lib/api";

type RoleUser = Pick<User, "is_admin" | "is_super_admin"> | null | undefined;

/** Un super-administrateur possede toujours les droits d'un administrateur. */
export function isAdminUser(user: RoleUser): boolean {
  return Boolean(user?.is_admin || user?.is_super_admin);
}

/** Espace d'accueil selon le role. */
export function homePathFor(user: RoleUser): "/admin" | "/espace-client" {
  return isAdminUser(user) ? "/admin" : "/espace-client";
}

/**
 * Chemin interne du site, ou `null`. Le navigateur lit « /\site.com » comme
 * « //site.com » : l'adresse est donc résolue comme il le ferait, puis son
 * origine comparée, au lieu de deviner les écritures dangereuses.
 */
export function internalPath(target?: string | null): string | null {
  if (!target?.startsWith("/")) return null;
  const base = "https://site.invalid";
  try {
    const url = new URL(target, base);
    if (url.origin !== base) return null;
    const path = url.pathname + url.search + url.hash;
    // « /.//site.com » se réduit à « //site.com », de nouveau externe.
    return path.startsWith("//") ? null : path;
  } catch {
    return null;
  }
}

/**
 * Destination de connexion sans croisement admin/client.
 * Un administrateur ne peut atterrir que dans `/admin`, un client jamais dans
 * `/admin`.
 */
export function roleSafeRedirect(user: RoleUser, redirectTo?: string | null): string {
  const home = homePathFor(user);
  const path = internalPath(redirectTo);

  if (!path || path === "/") return home;

  if (isAdminUser(user)) {
    return path.startsWith("/admin") ? path : home;
  }

  return path.startsWith("/admin") ? home : path;
}
