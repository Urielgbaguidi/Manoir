import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import test from "node:test";
import { protectPage } from "./csp-hashes.mjs";

const META =
  '<meta http-equiv="Content-Security-Policy" content="default-src &#x27;self&#x27;; script-src &#x27;self&#x27; &#x27;unsafe-inline&#x27; https://cdn.example; style-src &#x27;self&#x27; &#x27;unsafe-inline&#x27;"/>';
const page = (body, meta = META) =>
  `<html><head><meta charSet="utf-8"/><script src="/a.js"></script>${meta}</head><body>${body}</body></html>`;

test("chaque script en ligne a son empreinte et unsafe-inline disparaît des scripts", () => {
  const html = protectPage(page("<script>un('$&')</script><script>deux()</script>"));
  const scripts = html.match(/script-src ([^;]*)/)[1];

  for (const code of ["un('$&')", "deux()"]) {
    assert.ok(scripts.includes(`'sha256-${createHash("sha256").update(code).digest("base64")}'`));
  }
  assert.ok(!scripts.includes("unsafe-inline"));
  assert.ok(scripts.includes("https://cdn.example"));
  assert.match(html, /style-src 'self' 'unsafe-inline'/);
});

test("la CSP suit l'encodage et précède tous les scripts", () => {
  const html = protectPage(page("<script>un()</script>"));
  assert.match(
    html,
    /^<html><head><meta charSet="utf-8"\/><meta http-equiv="Content-Security-Policy"/
  );
});

test("relancer le calcul ne change rien", () => {
  const once = protectPage(page("<script>un()</script>"));
  assert.equal(protectPage(once), once);
});

test("une page sans CSP ou avec un attribut onclick est refusée", () => {
  assert.throws(() => protectPage(page("", "")), /0 balise/);
  assert.throws(() => protectPage(page('<a onclick="x()">x</a>')), /on…=/);
});
