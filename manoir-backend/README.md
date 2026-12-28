# Le Manoir - Backend

API Laravel de la plateforme Le Manoir.

Elle gere :

- utilisateurs,
- authentification par token API,
- categories d'appartements,
- appartements,
- disponibilites,
- reservations,
- paiements internes,
- documents,
- annulations,
- administration.

## Technologies

- PHP 8.3+
- Laravel 13
- Composer
- SQLite pour le developpement local
- MySQL possible en production selon l'hebergeur
- DomPDF installe via `barryvdh/laravel-dompdf`

## Installation locale

Le backend utilise SQLite en local. Si le fichier n'existe pas apres telechargement du projet, il faut le creer dans `database/database.sqlite`.

```powershell
composer install
if (!(Test-Path .env)) { copy .env.example .env }
if (!(Test-Path database\database.sqlite)) { New-Item -ItemType File database\database.sqlite | Out-Null }
php artisan key:generate
php artisan migrate
php artisan db:seed --class=UserSeeder
php artisan db:seed --class=RoomSeeder
php artisan storage:link
php artisan serve --host=127.0.0.1 --port=8000
```

Configuration locale attendue dans `.env` :

```env
APP_URL=http://localhost:8000
DB_CONNECTION=sqlite
```

API locale :

```text
http://localhost:8000/api
```

## Connexion Google personnalisee

Le bouton Google du frontend utilise le flux OAuth par code : le secret ne
quitte jamais l'API. Creer ou reutiliser un client OAuth de type **Application
Web** dans Google Cloud, autoriser l'origine du frontend (par exemple
`http://localhost:3000`) dans « Origines JavaScript autorisees », puis
renseigner dans le backend :

```env
GOOGLE_CLIENT_ID=...
GOOGLE_CLIENT_SECRET=...
```

Aucune URI de redirection n'est a declarer : le code vient de la fenetre
Google et l'API l'echange avec `redirect_uri=postmessage`.

La meme valeur `GOOGLE_CLIENT_ID` doit etre definie comme
`NEXT_PUBLIC_GOOGLE_CLIENT_ID` dans le frontend. Apres une modification de la
configuration de production, vider le cache Laravel avec `php artisan
config:clear` puis redemarrer l'API.

## Premier administrateur en production

`UserSeeder` est refuse en production : ses mots de passe sont publics. Creer un compte sur le site, confirmer l'adresse e-mail, puis :

```bash
php artisan tinker --execute 'App\Models\User::where("email", "ADRESSE")->firstOrFail()->forceFill(["is_admin" => true, "is_super_admin" => true])->save();'
```

Telephone et codes de secours perdus : retirer la double authentification du compte (elle sera a reactiver a la prochaine visite) :

```bash
php artisan auth:reset-two-factor ADRESSE
```

## Comptes de test (developpement uniquement)

### Admin

```text
Email: admin@manoir.com
Mot de passe: password123
(double authentification a activer a la premiere visite de l'administration)
```

### Client

```text
Email: client@test.com
Mot de passe: password123
```

## Modeles principaux

- `User`
- `Room`
- `RoomCategory`
- `Reservation`
- `Payment`
- `Notification`
- `SeasonalPrice`

## Categories et appartements

| Categorie | Appartements | Prix par nuit | Caution par jour |
| --- | --- | ---: | ---: |
| VIP 3 | Numero 3 | 30 000 FCFA | 500 000 FCFA |
| VIP 7 | Numero 7 | 40 000 FCFA | 500 000 FCFA |
| 2 Chambres | Numeros 2, 4, 6, 8 | 118 000 FCFA | 300 000 FCFA |
| 1 Chambre | Numeros 1, 5 | 85 000 FCFA | 200 000 FCFA |

## Routes publiques principales

```text
POST /api/register
POST /api/login
GET  /api/rooms/{slug}
GET  /api/room-categories
GET  /api/room-categories/{category}
POST /api/room-categories/{category}/check-availability
```

## Routes client protegees

```text
POST /api/logout
GET  /api/user
PUT  /api/user/profile
PUT  /api/user/password
POST /api/reservations
GET  /api/reservations
GET  /api/reservations/{id}
GET  /api/reservations/{id}/payments
POST /api/reservations/{id}/invoice-download
POST /api/reservations/{id}/cancel
POST /api/reservations/{id}/extension
POST /api/reservations/{reservationId}/payments/initiate
GET  /api/payments/{paymentId}/status
GET  /api/payments/{paymentId}/invoice
```

## Route webhook paiement

```text
POST /api/payments/{paymentId}/webhook
```

## Routes admin protegees

```text
GET    /api/admin/reservations
GET    /api/admin/occupied-rooms
POST   /api/admin/reservations/{id}/approve
POST   /api/admin/reservations/{id}/reject
POST   /api/admin/reservations/{id}/release-room
POST   /api/admin/reservations/{id}/extension/approve
POST   /api/admin/reservations/{id}/extension/reject
GET    /api/admin/room-categories
PUT    /api/admin/room-categories/{category}
POST   /api/admin/room-categories/{category}/media
GET    /api/admin/rooms
POST   /api/admin/rooms
GET    /api/admin/rooms/{room}
PUT    /api/admin/rooms/{room}
DELETE /api/admin/rooms/{room}
POST   /api/admin/rooms/{room}/media
GET    /api/admin/stats
GET    /api/admin/users
PUT    /api/admin/users/{id}
PUT    /api/admin/users/{id}/toggle-admin
DELETE /api/admin/users/{id}
```

## Statuts de reservation

| Statut | Role |
| --- | --- |
| `EN_ATTENTE` | Demande envoyee |
| `VALIDEE_PAIEMENT_REQUIS` | Demande acceptee, caution de réservation a payer sous 24h |
| `CONFIRMEE` | Caution payee |
| `REFUSEE` | Demande refusee |
| `EXPIREE` | Delai de paiement depasse, appartement libere |
| `SEJOUR_PAYE` | Frais de sejour payes |
| `ANNULEE` | Reservation annulee |
| `REMBOURSEE` | Remboursement effectue |
| `LIBEREE` | Occupation terminee par l'administrateur, appartement disponible |

## Reservation et occupation

La periode de reservation correspond a l'intervalle entre la date de demande et la date d'arrivee.

L'occupation d'un appartement correspond a l'intervalle entre la date d'arrivee et la date de depart.

Une annulation client est autorisee uniquement avant la date d'arrivee. A partir du jour d'arrivee, la periode de reservation est terminee, l'occupation reelle commence et l'API refuse l'annulation.

Le back-office expose `GET /api/admin/occupied-rooms` pour lister uniquement les appartements actuellement occupes. Une reservation est consideree comme une occupation en cours si :

- son statut est `CONFIRMEE` ou `SEJOUR_PAYE`,
- la date d'arrivee est atteinte,
- la date de depart n'est pas encore atteinte.

`POST /api/admin/reservations/{id}/release-room` permet a l'administrateur de liberer une occupation en cours. La reservation passe au statut `LIBEREE`, les champs `released_at`, `released_by_admin_id` et `release_notes` conservent l'historique, et l'appartement n'est plus pris en compte dans les conflits de disponibilite.

## Expiration des cautions

Quand une demande est acceptee par l'administrateur, `payment_deadline` est fixe a 24h apres la validation.

Pendant ce delai, l'appartement attribue est considere comme bloque pour les dates de la reservation.

Si le client ne paie pas la caution avant la fin du delai, ou si la date d'arrivee est atteinte avant le paiement :

- la reservation passe au statut `EXPIREE`,
- elle n'est plus prise en compte dans les conflits de disponibilite,
- l'appartement est automatiquement disponible pour les autres clients,
- le bouton de paiement de caution est desactive dans l'espace client.

Le backend expire les demandes depassees lors des appels API importants, et la commande suivante permet aussi de traiter les expirations et les relances en arriere-plan :

```bash
php artisan reservations:check-expirations
```

## Prolongation de sejour

Une reservation peut recevoir une demande de prolongation uniquement si :

- son statut est `CONFIRMEE`,
- le sejour a deja commence,
- au moins une journee du sejour est deja passee,
- le sejour n'est pas encore paye,
- aucune demande de prolongation n'est deja en attente.

Le client envoie une nouvelle date de depart via `POST /api/reservations/{id}/extension`.

Le backend verifie que le meme appartement reste disponible entre l'ancienne date de depart et la nouvelle date demandee.

Tant que la demande est en attente, le client peut changer la date via `PUT /api/extensions/{id}` : memes controles, prix recalcule, administration prevenue par mail.

Cote administrateur :

- `POST /api/admin/reservations/{id}/extension/approve` accepte la prolongation, met a jour `check_out` et recalcule `stay_amount`.
- `POST /api/admin/reservations/{id}/extension/reject` rejette la prolongation avec un motif obligatoire.

Les champs `extension_status`, `extension_previous_check_out`, `extension_requested_check_out`, `extension_requested_at`, `extension_processed_at` et `extension_admin_notes` conservent l'historique de la demande.

## Disponibilites et Google Agenda

Un appartement est indisponible si son agenda Google contient un evenement sur ces dates, ou si une reservation du site le retient.

- Avec un compte de service (`GOOGLE_CALENDAR_CREDENTIALS`) et les ID d'agenda (`GOOGLE_CALENDAR_ID_1` a `8`), le site relit l'API Google Agenda avant de repondre : toujours pour une demande, une validation, une prolongation ou un paiement ; au plus toutes les 60 secondes pour le catalogue.
- Si Google ne repond pas, la derniere lecture connue est utilisee.
- Les sejours payes sont ecrits dans l'agenda de l'appartement, puis retires en cas d'annulation.
- `php artisan calendar:create adresse@gmail.com` cree les agendas manquants et les partage avec cette adresse. Relancee (ou lancee sur un autre serveur avec la meme cle), elle retrouve les agendas deja crees.
- `php artisan calendar:sync` verifie la connexion de chaque agenda.

## Paiement actuel

Le backend cree les paiements et met a jour les reservations via les routes de paiement.

Quatre prestataires sont integres, chacun avec sa page ou sa fenetre officielle. `PAYMENT_PROVIDER` (`moneroo`, `fedapay`, `kkiapay` ou `feexpay`) choisit celui des nouveaux paiements ; un paiement deja ouvert reste suivi chez le prestataire qui l'a cree. Les cles restent dans `.env`.

### Moneroo (page hebergee)

- `POST /api/reservations/{id}/payments` (ou `/api/extensions/{id}/payments`) cree le paiement chez Moneroo avec la cle secrete et renvoie le lien de sa page (`moneroo.payment_url`). Aucune cle n'est envoyee au navigateur ;
- le client paie sur cette page, puis revient sur sa reservation ;
- `POST /api/payments/{id}/verify` relit le statut chez Moneroo, en sandbox comme en live ;
- `POST /api/webhooks/moneroo` controle la signature (`X-Moneroo-Signature`) avec `MONEROO_WEBHOOK_SECRET`, puis relit le statut chez Moneroo ;
- un paiement interrompu est repris sur la meme page ; apres un echec ou une annulation, definitifs chez Moneroo, l'essai suivant ouvre un nouveau paiement.

Moneroo s'appuie sur des operateurs a connecter dans son tableau de bord (FedaPay, KkiaPay, FeexPay...). Sa passerelle de test integree n'accepte que le dollar : connecter un operateur en sandbox pour tester en FCFA, ou mettre `MONEROO_CURRENCY=USD` (pris en compte en sandbox seulement). `MONEROO_SANDBOX` doit correspondre a la cle, sinon le paiement reste ferme.

### FedaPay (Checkout.js ou page hebergee)

- `POST /api/reservations/{id}/payments` (ou `/api/extensions/{id}/payments`) cree la transaction chez FedaPay avec la cle secrete, donc avec un montant fixe par le serveur, et renvoie sous `fedapay` la cle publique et l'identifiant de la transaction ;
- `FEDAPAY_CHECKOUT_MODE=popup` ouvre Checkout.js sur le site ; `page` envoie le client sur la page de paiement FedaPay (`fedapay.payment_url`), puis le ramene sur sa reservation ;
- `POST /api/payments/{id}/verify` relit le statut chez FedaPay, en sandbox comme en live ;
- `POST /api/webhooks/fedapay` recoit les evenements `transaction.*`. La signature (`X-FEDAPAY-SIGNATURE`) est controlee avec `FEDAPAY_WEBHOOK_SECRET`, puis le statut est relu chez FedaPay.

Les cles doivent correspondre a `FEDAPAY_ENVIRONMENT` (`pk_sandbox_` / `sk_sandbox_`, ou `pk_live_` / `sk_live_`), sinon le paiement en ligne reste ferme. Apres un changement de `.env` : `php artisan config:clear`.

### KkiaPay (widget JavaScript)

- `POST /api/reservations/{id}/payments` (ou `/api/extensions/{id}/payments`) renvoie sous `kkiapay` la cle publique, le montant, notre reference et le compte du client ;
- le widget cree la transaction, puis `POST /api/payments/{id}/verify` (`transaction_id`) relit son statut, son montant et sa reference chez KkiaPay, en sandbox comme en live ;
- `POST /api/webhooks/kkiapay` controle `x-kkiapay-secret` avec `KKIAPAY_WEBHOOK_SECRET`, puis relit la transaction chez KkiaPay ;
- apres un echec, le client peut retenter dans la meme fenetre : le paiement passe en echec (`status` = `failed`, `provider_status` = `DECLINED`) mais un second essai accepte le confirme encore.

### FeexPay (SDK JavaScript)

- `POST /api/reservations/{id}/payments` (ou `/api/extensions/{id}/payments`) prepare la tentative et renvoie sous `feexpay` la configuration du SDK ainsi que le compte du client (nom, e-mail, telephone) qui pre-remplit la fenetre FeexPay ;
- la cle API ne quitte jamais le serveur : le SDK recoit un jeton factice et ses appels passent par `POST /api/payments/{id}/feexpay/{operation}` et `GET /api/payments/{id}/feexpay/status/{reference}`. Le serveur y ajoute la cle et impose la boutique, le montant, la devise et la reference ;
- `POST /api/payments/{id}/verify` (`transaction_id` annonce par la fenetre) interroge FeexPay, seule source fiable du statut en LIVE.

Aucun fichier de secret de paiement ne doit etre ajoute au depot.

## Medias

Les medias uploades par l'administration sont stockes dans :

```text
storage/app/public/room-categories
```

La commande suivante est necessaire pour les servir publiquement :

```bash
php artisan storage:link
```

## Verification

```bash
php artisan test
vendor/bin/pint --test
php artisan route:list
php artisan reservations:check-expirations
```
