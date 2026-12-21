# Checklist sécurité — avant déploiement de Le Manoir

Destiné à l'agent qui prépare la mise en production. **Ne jamais deviner une valeur de production : la lire dans le secret store / la config de l'hébergeur.** Aucun secret ne doit être collé dans ce fichier ni dans un commit.

---

## 1. État actuel (audité et corrigé en local)

Ces points ont été corrigés dans le dépôt et sont couverts par `manoir-backend/tests/Feature/OwaspAuditProofTest.php` :

| Correctif | Fichier | Comportement attendu |
|---|---|---|
| Aucun proxy approuvé par défaut | `config/trustedproxy.php`, `.env.example` | `TRUSTED_PROXIES` vide en local → `X-Forwarded-For` ignoré, `$request->ip()` = `REMOTE_ADDR` |
| Origine vérifiée sur les POST d'auth publics | `routes/api.php` (groupe `auth`) | `Origin` non autorisé → `403` ; absence d'`Origin` = client non navigateur → accepté |
| Réauthentification pour nommer/déclasser un admin | `routes/api.php` (`toggle-admin` + `reauth`) | Session dont `reauthenticated_at` a > 10 min → `403` avec `reason: reauthentication_required` |
| Mode FeexPay forcé en LIVE en production | `config/feexpay.php` | En `APP_ENV=production`, `FEEXPAY_MODE` est ignoré et forcé à `LIVE` (le résultat du widget navigateur ne peut jamais valider un paiement) |

Vérification locale : `php artisan test --compact` → **453 tests / 453 réussis**.

---

## 2. Values `.env` à positionner en production (backend)

Vérifier chaque ligne avec la personne qui possède les secrets. Ne jamais mettre de joker dans les origines.

| Variable | Valeur attendue | Pourquoi |
|---|---|---|
| `APP_ENV` | `production` | Active `force_https`, le durcissement production et le garde-fou FeexPay |
| `APP_DEBUG` | `false` | Aucune trace de pile / SQL affichée |
| `APP_KEY` | clé unique générée par `php artisan key:generate` | Chiffrement des cookies/2FA ; jamais réutilisée d'un autre environnement |
| `APP_URL` | `https://<domaine-api>` | URLs absolues, schéma HTTPS |
| `FORCE_HTTPS` | `true` (défaut en production) | Refuse le HTTP en 426 |
| `FRONTEND_URL` | origine exacte du site, ex. `https://www.lemanoir.bj` | Base de l'allowlist CORS **et** de `trusted.origin` |
| `CORS_EXTRA_ORIGINS` | liste exacte séparée par des virgules, ou vide | Aucun `*` ni regex large |
| `TRUSTED_PROXIES` | **IP exacte du reverse proxy** (liste séparée par virgules si plusieurs) | Sans cela les limiteurs par IP sont contournables ; **jamais `*`** sauf si l'API n'est joignable que via ce proxy |
| `SESSION_SECURE_COOKIE` | `true` | Cookies de session HTTPS only |
| `SESSION_DOMAIN` | vide (`null`) | Sauf besoin multi-sous-domaines |
| DB | utilisateur applicatif **non root/admin**, mot de passe dédié | Moindre privilège |
| `PAYMENT_PROVIDER` | `moneroo` / `fedapay` / `kkiapay` / `feexpay` | Choix explicite, pas une valeur par défaut implicite |
| `FEEXPAY_MODE` | `LIVE` | Forcé par le code en production, mais renseigner quand même |
| Clés API + secrets webhook des 4 prestataires | valeurs réelles du tableau de bord | Signature HMAC vérifiée ; jamais de valeur « test_ » en production |
| `GOOGLE_*` / fichier de compte de service | stocké hors dépôt (`storage/*.json` est ignoré) | Accès aux agendas |
| `MAIL_*`, `LOG_*`, monitoring | values de production | Journalisation et alertes |

Le frontend ne doit contenir **que** des clés `NEXT_PUBLIC_*`. Vérifier : `git ls-files manoir-frontend/.env` doit être vide ; versionner uniquement `.env.example`.

---

## 3. Reverse proxy / réseau

- [ ] L'API n'est **pas** exposée directement : seul le reverse proxy peut joindre le backend.
- [ ] Le proxy **remplace** `X-Forwarded-For` (ne l'ajoute pas) et `TRUSTED_PROXIES` = son IP exacte.
- [ ] HTTPS terminé au proxy avec redirection HTTP → HTTPS et HSTS. `SecurityHeaders` refuse déjà le HTTP en 426 quand `APP_ENV=production`.
- [ ] Vérifier les en-têtes : `curl -sSI https://<domaine-api>/api/rooms` → `Content-Security-Policy`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`, `Strict-Transport-Security`.
- [ ] Vérifier la redirection : `curl -sSI http://<domaine-api>/` → `301` vers `https://`.
- [ ] Vérifier que le CDN/WAF n'écrase pas ces en-têtes.

---

## 4. Dépendances (mises à jour le 2026-12-21)

- [x] `composer update` effectué : `laravel/framework` v13.48.0, `symfony/http-foundation` v7.4.27, 55 paquets mis à jour. **`composer audit` → 0 avis.**
- [x] `npm audit fix` effectué : 7 paquets mis à jour. **`npm audit` → 0 vulnérabilités.** `npm run build` validé.
- [ ] **Versionner les fichiers lock** : `manoir-backend/composer.lock` et `manoir-frontend/package-lock.json` doivent partir en production (ils verrouillent les versions corrigées).
- [ ] Rejouer les audits juste avant le déploiement : `composer audit` et `npm audit --audit-level=low`.
- [ ] En production : `composer install --no-dev --optimize-autoloader` (les paquets dev ne doivent pas être installés).
- [ ] Les routes de debug/outils (`swagger`, `up`, `_boost/*`, routes `laravel/boost` en dev) doivent être inaccessibles ou protégées en production. Vérifier avec `php artisan route:list --json`.
- [ ] `npm warn install-scripts` : `unrs-resolver` a un script postinstall non approuvé. À examiner (`npm install-scripts ls`) puis approuver seulement si nécessaire pour la CI.

---

## 5. Commandes à exécuter avant le déploiement

```bash
cd manoir-backend
php artisan config:clear
php artisan config:cache
php artisan route:list --json          # vérifier les middlewares des groupes admin/auth
php artisan test --compact             # doit être 453/453
vendor/bin/pint --test                 # style
php artisan about --only=environment   # APP_ENV / APP_DEBUG / PHP
```

Contrôler les valeurs résolues **sans afficher les secrets** :

```bash
php artisan config:show app.env
php artisan config:show app.debug
php artisan config:show trustedproxy.proxies     # doit être l'IP du proxy, jamais *
php artisan config:show cors.allowed_origins     # origines exactes, aucun *
php artisan config:show feexpay.mode             # LIVE
php artisan config:show session.secure           # true
```

---

## 6. Tests de contrôle après déploiement (staging)

| Contrôle | Commande / action | Résultat attendu |
|---|---|---|
| IP non falsifiable | Envoyer > 6 `POST /api/auth/register` avec `X-Forwarded-For` qui change à chaque fois | Le 6ᵉ donne `429` et **tous les suivants aussi** (pas de nouveau compartiment) |
| Login CSRF | `curl -X POST -H 'Origin: https://evil.example' -H 'Content-Type: application/json' https://<api>/api/auth/login -d '{"email":"x@y.z","password":"x"}'` | `403` |
| Origine autorisée | idem avec l'origine exacte du frontend | Traitement normal (pas de 403 lié à l'origine) |
| Réauth admin | Avec un token super-admin dont la session a plus de 10 min, `PUT /api/admin/users/{id}/toggle-admin` | `403`, `reason: reauthentication_required` |
| Paiement | Démarrer un paiement et annoncer un `outcome=success` côté navigateur sans transaction réelle chez le prestataire | **Aucun** passage en `success` (mode LIVE forcé) |
| Webhooks | Envoyer un payload avec une signature invalide aux 4 endpoints `/api/webhooks/*` | Rejet (`401`/`403`), aucun état modifié |
| Stockage | `PUT /storage/{path}` | `404` en production |
| Fichiers statiques | `GET /storage/...` uniquement via les URL prévues | Pas de listing, pas d'accès aux fichiers privés |

---

## 7. Hygiène des secrets et supervision

- [ ] `.env` backend non versionné : `git ls-files manoir-backend/.env` doit être vide.
- [ ] Aucune clé API, jeton, mot de passe ou code dans les logs : `app/Services/Auth/SecurityLogger.php` filtre les champs sensibles et `bootstrap/app.php` utilise `dontFlash`. Vérifier un extrait de log de staging.
- [ ] Monitoring actif et **alertant quelqu'un** (Sentry/Telescope/Pail ou équivalent) : des logs seuls ne suffisent pas.
- [ ] Comptes de démonstration (`admin@manoir.com`, `client@test.com`) absents en production — le seeder refuse déjà de les créer en `APP_ENV=production` (voir `tests/Feature/ProductionSafetyTest.php`).
- [ ] Sauvegardes DB et préparation d'une rotation des secrets (`APP_KEY`, `JWT_SECRET`, secrets webhook) en cas d'incident.

---

## 8. Points encore ouverts (à arbitrer avec le propriétaire)

- **Dépendances** : résolu — `composer audit` et `npm audit` sont à 0 avis après mise à jour des lock files. Penser à rejouer les audits le jour du déploiement.
- **Session web** : `config/session.php` (`secure`, `encrypt`) n'est utilisé que marginalement, l'auth principale reposant sur les cookies JWT durcis. Confirmer `SESSION_SECURE_COOKIE=true` de toute façon.
- **Race condition des invitations** : `findValid()` est appelé hors transaction dans `AdminInvitationController.php`. La contrainte d'unicité sur l'e-mail bloque la création d'un second admin, mais deux acceptations concurrentes peuvent renvoyer une erreur. À envelopper dans une transaction si le cas se présente.
