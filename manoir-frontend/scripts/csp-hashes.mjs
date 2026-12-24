/**
 * Empreintes SHA-256 de la CSP, calculées après `next build` (npm run build).
 *
 * Le site est un export statique : aucun serveur ne peut poser un nonce par
 * visite. Chaque page de `out/` reçoit donc l'empreinte de ses propres scripts
 * en ligne, à la place de `'unsafe-inline'`. La politique de départ vient de
 * `lib/security.ts`, par la balise <meta> de `app/layout.tsx`.
 *
 * La balise est remontée avant tout script (une CSP en <meta> ne protège que
 * ce qui la suit), juste après l'encodage, que les navigateurs cherchent dans
 * les 1024 premiers octets. Le build échoue si une page n'est pas protégée.
 */
import { createHash } from "node:crypto";
import { readFileSync, readdirSync, writeFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const CSP_META = /<meta http-equiv="Content-Security-Policy" content="([^"]*)"\s*\/?>/gi;
const CHARSET_META = /<meta charset="[^"]*"\s*\/?>/i;
const INLINE_SCRIPT = /<script(?![^>]*\ssrc=)[^>]*>([\s\S]*?)<\/script>/gi;
const ANY_SCRIPT = /<script[^>]*>[\s\S]*?<\/script>/gi;
const REMOVED_SOURCES = /^'unsafe-(?:inline|eval)'$/;

/**
 * Seul code en attribut autorisé : la fenêtre FeexPay met ainsi les noms en
 * majuscules (`oninput`). `'unsafe-hashes'` n'ouvre que ce texte exact.
 */
export const FEEXPAY_HANDLER = "this.value = this.value.toUpperCase()";

function hashOf(script) {
  // Le navigateur calcule l'empreinte après avoir normalisé les fins de ligne.
  const normalized = script.replace(/\r\n?/g, "\n");
  return `'sha256-${createHash("sha256").update(normalized).digest("base64")}'`;
}

function strictPolicy(policy, hashes) {
  let found = false;
  const directives = policy.split(";").map((directive) => {
    const [name, ...sources] = directive.trim().split(/\s+/);
    if (name !== "script-src") return directive.trim();
    found = true;
    const kept = sources.filter((source) => !REMOVED_SOURCES.test(source));
    return [name, ...new Set([...kept, ...hashes])].join(" ");
  });
  if (!found) throw new Error("directive script-src absente de la CSP");
  return directives.join("; ");
}

/** Page avec sa CSP stricte. Relancer la fonction donne le même résultat. */
export function protectPage(html) {
  const metas = [...html.matchAll(CSP_META)];
  if (metas.length !== 1) throw new Error(`${metas.length} balise(s) CSP au lieu d'une`);
  if (/<[a-z][^>]*\son[a-z]+=/i.test(html.replace(ANY_SCRIPT, ""))) {
    throw new Error("attribut on…= en ligne, que la CSP bloquerait");
  }

  const charset = html.match(CHARSET_META)?.[0];
  if (!charset || !html.includes("<head>")) throw new Error("<head> ou encodage introuvable");

  const hashes = [
    ...[...html.matchAll(INLINE_SCRIPT)].map((match) => hashOf(match[1])),
    "'unsafe-hashes'",
    hashOf(FEEXPAY_HANDLER)
  ];
  const policy = strictPolicy(metas[0][1].replace(/&#x27;/g, "'"), hashes);
  const meta = `<meta http-equiv="Content-Security-Policy" content="${policy}"/>`;

  // Fonctions de remplacement : un « $ » du texte ne doit pas être interprété.
  return html
    .replace(metas[0][0], () => "")
    .replace(charset, () => "")
    .replace("<head>", () => `<head>${charset}${meta}`);
}

function run() {
  const out = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "out");
  const pages = readdirSync(out, { recursive: true }).filter((file) => file.endsWith(".html"));
  const errors = pages.length ? [] : ["aucune page dans out/"];

  const protectedPages = pages.flatMap((page) => {
    try {
      return [[page, protectPage(readFileSync(path.join(out, page), "utf8"))]];
    } catch (error) {
      errors.push(`${page} : ${error.message}`);
      return [];
    }
  });

  if (errors.length) {
    console.error(`CSP : build refusé.\n- ${errors.join("\n- ")}`);
    process.exit(1);
  }

  protectedPages.forEach(([page, html]) => writeFileSync(path.join(out, page), html));
  console.log(
    `CSP : ${pages.length} pages protégées par empreintes, sans 'unsafe-inline' pour les scripts.`
  );

  if (/connect-src[^;]*http:\/\//.test(protectedPages[0][1])) {
    console.warn(
      "Attention : l'API de ce build est en http. Ne pas mettre ce dossier out/ en ligne."
    );
  }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) run();
