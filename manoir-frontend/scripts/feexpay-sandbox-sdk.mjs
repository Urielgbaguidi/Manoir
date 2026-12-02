// Régénère public/feexpay-sdk/sandbox.js à partir du SDK JavaScript OFFICIEL
// FeexPay : URL de l'API sandbox, retour marchand direct et URL de retour du
// paiement prise dans callback_url (au lieu de la page courante).
//
// Pourquoi : le SDK officiel interroge toujours l'API de production, qui ne
// connaît pas les boutiques sandbox (fenêtre jamais disponible). En LIVE, le
// script officiel est chargé tel quel depuis FeexPay.
//
// Usage : npm run feexpay:sandbox-sdk
import { mkdir, writeFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const SOURCE = "https://api-v2.feexpay.me/feexpay-javascript-sdk/index.js";
const SANDBOX_API = "https://sandbox-api.feexpay.me";
const target = join(
  dirname(fileURLToPath(import.meta.url)),
  "..",
  "public",
  "feexpay-sdk",
  "sandbox.js"
);

const response = await fetch(SOURCE);
if (!response.ok) throw new Error(`SDK FeexPay introuvable (HTTP ${response.status})`);
const code = await response.text();

const baseUrl = /baseUrl\s*:\s*'https:\/\/api-v2\.feexpay\.me'/;
if (!baseUrl.test(code)) {
  throw new Error("URL de l'API introuvable dans le SDK FeexPay : vérifier la nouvelle version.");
}

// Retour marchand : le SDK affiche son écran de résultat après le callback.
// On le supprime pour rediriger immédiatement vers la page de réservation
// (succès comme échec), qui affiche elle-même le toast.
const resultModalAnchor =
  /(\n[ \t]*\/\/ Show the modal[ \t]*\r?\n[ \t]*FeexPayConfig\.resultModalElement\.style\.opacity[ \t]*=[ \t]*'1';)/;
if (!resultModalAnchor.test(code)) {
  throw new Error(
    "Bloc d'affichage du résultat introuvable dans le SDK FeexPay : vérifier la nouvelle version."
  );
}

const directReturnPatch = `
      // Retour marchand configuré : redirection immédiate, sans écran de
      // confirmation (le succès a déjà redirigé plus haut).
      if (isSuccess && FeexPayConfig.options.callback_url) {
        return;
      }
      if (status === 'FAILED' && FeexPayConfig.options.error_callback_url) {
        redirectToMerchantUrl(FeexPayConfig.options.error_callback_url, reference);
        return;
      }
$1`;

// Remplacements de texte. Un correctif déjà présent dans le SDK officiel
// (FeexPay a repris celui de callback_url) est ignoré.
const textPatches = [
  // Le retour du paiement doit pointer vers callback_url (page de réservation
  // avec le paiement à vérifier), pas vers la page courante.
  {
    from: "      const fullUrl = window.location.href;",
    to: "      const fullUrl = FeexPayConfig.options.callback_url || window.location.href;"
  },
  {
    from: "        return_url: window.location.href,",
    to: "        return_url: FeexPayConfig.options.callback_url || window.location.href,"
  },
  // Paiement par carte : le SDK officiel n'envoie pas callback_info, que
  // requesttopay/init accepte pourtant. Sans lui, le webhook FeexPay ne porte
  // pas l'identifiant du paiement et ne peut pas le régler si le client ne
  // revient pas sur le site (bouton « Terminer » du reçu jamais cliqué).
  {
    from: "      if (country) paymentData.country = country;",
    to: `      if (country) paymentData.country = country;
      if (FeexPayConfig.options.callback_info) paymentData.callback_info = FeexPayConfig.options.callback_info;`
  }
];

const pendingPatches = textPatches.filter(({ to }) => !code.includes(to));
for (const { from } of pendingPatches) {
  if (!code.includes(from)) {
    throw new Error(
      `Ancre « ${from.trim()} » introuvable dans le SDK FeexPay : vérifier la nouvelle version.`
    );
  }
}

const header = `/*
 * Copie SANDBOX du SDK JavaScript officiel FeexPay (${SOURCE}).
 * Modifications : baseUrl -> ${SANDBOX_API} ; retour marchand immédiat (pas
 * d'écran de confirmation après un paiement réussi ou échoué) ; URL de retour
 * du paiement = callback_url ; callback_info transmis au paiement par carte.
 * Générée par scripts/feexpay-sandbox-sdk.mjs le ${new Date().toISOString().slice(0, 10)}. Ne pas modifier à la main.
 */
`;

let patched = code
  .replace(baseUrl, `baseUrl: '${SANDBOX_API}'`)
  .replace(resultModalAnchor, directReturnPatch);
for (const { from, to } of pendingPatches) {
  patched = patched.replace(from, to);
}

await mkdir(dirname(target), { recursive: true });
await writeFile(target, header + patched);
console.log(`SDK sandbox écrit : ${target}`);
