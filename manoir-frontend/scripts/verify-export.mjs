/**
 * Vérification du site exporté dans un vrai navigateur.
 *
 * Prérequis : `npm run build`. Lancement : `npm run verify:export`
 *   VERIFY_URL=http://… pour contrôler un autre serveur (Apache, Nginx).
 *   PLAYWRIGHT_CHANNEL=msedge pour utiliser un navigateur installé.
 *
 * Contrôle, en ouvrant chaque page directement par son adresse :
 * - réponse 200, React démarré, aucun blocage par la CSP ;
 * - un script ou un attribut on…= ajouté est bloqué, sauf celui de FeexPay ;
 * - liens des mails, retours de paiement, fiches inconnues, « / » final, 404.
 * Aucun appel ne sort de la machine : l'API et les prestataires sont coupés.
 */
import assert from "node:assert/strict";
import { readdirSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { chromium } from "playwright";
import { FEEXPAY_HANDLER } from "./csp-hashes.mjs";
import { startServer } from "./serve-out.mjs";

const PORT = Number(process.env.VERIFY_PORT || 4174);
const PARALLEL_PAGES = 4;
const out = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "out");

/** Adresses ouvertes depuis un mail, un prestataire ou un favori. */
const DIRECT_LINKS = [
  "/rooms",
  "/rooms/vip-3",
  "/rooms/appartement-vip?unit=vip-7",
  "/admin/paiements",
  "/admin/reservations?type=reservation&id=1",
  "/auth/confirmer-email?email=a%40example.com&token=x",
  "/auth/nouveau-mot-de-passe?token=x&email=a%40example.com",
  "/auth/invitation?email=a%40example.com&token=x",
  "/espace-client/reservations?reservation=1",
  "/espace-client/reservations?reservation=1&payment=25?id=4242&status=approved",
  "/espace-client/paiement/retour?payment=1?ref=abc"
];

const pages = readdirSync(out, { recursive: true })
  .map((file) => file.replaceAll("\\", "/"))
  .filter((file) => file.endsWith(".html") && !["404.html", "index.html"].includes(file))
  .map((file) => `/${file.slice(0, -".html".length)}`);

const server = process.env.VERIFY_URL ? null : await startServer(PORT);
const baseUrl = process.env.VERIFY_URL ?? `http://localhost:${PORT}`;
const host = new URL(baseUrl).host;
const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL });
const context = await browser.newContext({
  // Derrière un proxy, HTTPS est annoncé ainsi : pas de redirection en local.
  extraHTTPHeaders: { "X-Forwarded-Proto": "https" }
});
await context.route(
  (url) => url.host !== host,
  (route) => route.abort()
);
await context.addInitScript(() => {
  window.__blocked = [];
  document.addEventListener("securitypolicyviolation", (event) =>
    window.__blocked.push(`${event.effectiveDirective} ${event.blockedURI}`)
  );
});

const failures = [];

async function check(url, expectedStatus = 200) {
  const page = await context.newPage();
  const problems = [];
  page.on("pageerror", (error) => problems.push(`erreur : ${error.message.slice(0, 200)}`));
  try {
    const response = await page.goto(baseUrl + url, { waitUntil: "load" });
    if (response.status() !== expectedStatus) problems.push(`réponse ${response.status()}`);
    await page.waitForFunction(
      () => Object.keys(document.body).some((key) => key.startsWith("__react")),
      null,
      { timeout: 10000 }
    );
    await page.waitForTimeout(500);
    problems.push(
      ...(await page.evaluate(() => window.__blocked)).map((item) => `bloqué : ${item}`)
    );
    const injected = await page.evaluate((feexpayHandler) => {
      const script = document.createElement("script");
      script.textContent = "window.__injected = true";
      const box = document.createElement("div");
      box.innerHTML =
        '<input oninput="window.__injected = true" /><input oninput="' + feexpayHandler + '" />';
      document.body.append(script, box);
      const [hostile, feexpay] = box.children;
      feexpay.value = "awa";
      [hostile, feexpay].forEach((input) => input.dispatchEvent(new Event("input")));
      box.remove();
      return { hostile: window.__injected === true, feexpay: feexpay.value === "AWA" };
    }, FEEXPAY_HANDLER);
    if (injected.hostile) problems.push("un script ajouté dans la page s'exécute");
    if (!injected.feexpay) problems.push("la saisie de la fenêtre FeexPay est bloquée");
  } catch (error) {
    problems.push(error.message.split("\n")[0]);
  } finally {
    await page.close();
  }
  if (problems.length) failures.push(`${url}\n    ${[...new Set(problems)].join("\n    ")}`);
}

try {
  const checks = [
    ["/"],
    ...[...new Set([...pages, ...DIRECT_LINKS])].map((url) => [url]),
    ["/adresse-inconnue", 404],
    ["/rooms/a/b", 404]
  ];
  const total = checks.length;
  await Promise.all(
    Array.from({ length: PARALLEL_PAGES }, async () => {
      for (let next = checks.shift(); next; next = checks.shift()) await check(...next);
    })
  );

  const slash = await fetch(`${baseUrl}/rooms/?unit=vip-3`, {
    redirect: "manual",
    headers: { "X-Forwarded-Proto": "https" }
  });
  assert.equal(slash.status, 301, "« /rooms/ » doit rediriger");
  assert.match(slash.headers.get("location") ?? "", /\/rooms\?unit=vip-3$/);

  assert.equal(failures.length, 0, `\n  ${failures.join("\n  ")}`);
  console.log(`Export vérifié : ${total} adresses, CSP active, aucun blocage.`);
} finally {
  await browser.close();
  server?.close();
}
