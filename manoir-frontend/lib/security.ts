/**
 * Content Security Policy du site (export statique : pas de serveur Next pour
 * poser des en-têtes, elle est donc aussi émise en <meta>, et doublée par les
 * en-têtes de `public/.htaccess` sur l'hébergement).
 *
 * `'unsafe-inline'` reste nécessaire pour les scripts : l'export statique de
 * Next injecte des scripts en ligne et ne permet pas de nonce. La politique
 * limite en revanche toutes les ORIGINES : un script injecté ne peut ni
 * charger de code externe, ni envoyer de données ailleurs qu'à l'API.
 */
const API_URL = process.env.NEXT_PUBLIC_API_URL || "http://localhost:8000/api";

function originOf(url: string): string {
  try {
    return new URL(url).origin;
  } catch {
    return "";
  }
}

const apiOrigin = originOf(API_URL);

/*
 * Fenêtre du SDK JavaScript officiel FeexPay : script (LIVE), appels API
 * (LIVE et copie sandbox servie par le site), polices importées par sa
 * fenêtre et logo FeexPay. La page carte FeexPay est une simple redirection.
 */
const FEEXPAY = {
  script: "https://api-v2.feexpay.me",
  api: "https://api-v2.feexpay.me https://sandbox-api.feexpay.me",
  style: "https://fonts.cdnfonts.com https://fonts.googleapis.com",
  font: "https://fonts.cdnfonts.com https://fonts.gstatic.com",
  img: "https://feexpay.me"
};

/*
 * Checkout.js, la fenêtre officielle FedaPay : script et image d'attente
 * (cdn), puis page de paiement affichée dans une iframe, vers laquelle le
 * script envoie un formulaire (sandbox-checkout ou checkout.fedapay.com).
 */
const FEDAPAY = {
  cdn: "https://cdn.fedapay.com",
  checkout: "https://sandbox-checkout.fedapay.com https://checkout.fedapay.com"
};

/* Widget officiel KkiaPay : script, puis fenêtre affichée dans une iframe. */
const KKIAPAY = {
  script: "https://cdn.kkiapay.me",
  widget: "https://widget-v3.kkiapay.me"
};

export const CONTENT_SECURITY_POLICY = [
  "default-src 'self'",
  `script-src 'self' 'unsafe-inline' https://accounts.google.com/gsi/client ${FEEXPAY.script} ${FEDAPAY.cdn} ${KKIAPAY.script}`,
  `style-src 'self' 'unsafe-inline' https://accounts.google.com/gsi/style ${FEEXPAY.style}`,
  `img-src 'self' data: blob: https://images.unsplash.com https://*.googleusercontent.com ${apiOrigin} ${FEEXPAY.img} ${FEDAPAY.cdn}`,
  `media-src 'self' blob: ${apiOrigin}`,
  `font-src 'self' data: ${FEEXPAY.font}`,
  `connect-src 'self' ${apiOrigin} https://accounts.google.com/gsi/ ${FEEXPAY.api}`,
  `frame-src https://accounts.google.com/gsi/ ${FEDAPAY.checkout} ${KKIAPAY.widget}`,
  "object-src 'none'",
  "base-uri 'self'",
  `form-action 'self' ${FEDAPAY.checkout}`
]
  .map((directive) => directive.trim())
  .join("; ");
