# Le Manoir : ce qu'il reste à voir

Noté le 20/12/2026. Cochez au fur et à mesure.

## 1. À faire en premier

- [ ] Enregistrer le travail dans Git (commit et push). Pas encore fait : corrections du backend, délai de paiement strict, fermeture de la fenêtre de paiement.

## 2. Informations à donner

- [ ] **Téléphone et WhatsApp** : les numéros affichés sont provisoires (`+229 00 00 00 00`). Fichier `manoir-frontend/lib/site.ts`.
- [ ] **Adresse e-mail de contact** : `contact@lemanoir.com` ou une adresse en `lemanoir.bj` ?
- [ ] **Ancienne page facture** : elle contient un autre faux numéro et `contact@manoir.com`. À aligner sur les vraies coordonnées. Fichier `manoir-backend/app/Http/Controllers/Api/InvoiceController.php`.
- [ ] **Texte de l'accueil** : il parle d'une « bibliothèque botanique » et d'une « sélection musicale soignée ». Est-ce que ça existe vraiment ? Sinon, on retire.
- [ ] **Réseaux sociaux** : donner les liens s'il faut les afficher.
- [ ] **Pages légales** : mentions légales, conditions, confidentialité. Elles n'existent pas encore.
- [ ] **Les 4 avis** de la page d'accueil : à retirer par vous, comme prévu.

## 3. À décider

- [ ] **Marge de 5 minutes** : un paiement envoyé juste avant l'heure limite peut être confirmé par FeexPay jusqu'à 5 minutes après. Est-ce que 5 minutes vous va ?
- [ ] **Design** : mettre les cartes de la page « Nos appartements » et les menus des espaces client et admin dans le même style que l'accueil ?

## 4. Petits défauts connus

- [ ] **Messages de séjour** : le message de bienvenue (jour d'arrivée) et celui de la veille du départ ne partent que pour l'ancienne formule avec acompte. Un client qui paie tout ne les reçoit pas.
- [ ] **Base neuve** : l'installation avec les données de départ s'arrête, car les appartements sont créés deux fois.
- [ ] **Prix de l'appartement VIP 7** : 45 000 F dans votre base actuelle, mais 40 000 F sur une base neuve. À corriger avant la mise en ligne.

## 5. Le jour de la mise en ligne

- [ ] Mettre les vraies clés FeexPay et passer du mode test au mode réel.
- [ ] Configurer le **webhook FeexPay** avec l'adresse du vrai site. Sans lui, un client dont la connexion coupe peut avoir payé sans que le site le sache.
- [ ] Faire tourner la **tâche planifiée de Laravel chaque minute** (`php artisan schedule:run`). Elle fait expirer les réservations et interroge FeexPay à l'heure limite.
- [ ] Lancer `php artisan migrate`.
- [ ] Régler `TRUSTED_PROXIES` selon l'hébergeur.
- [ ] Créer le premier administrateur : voir « Premier administrateur en production » dans `manoir-backend/README.md`.
- [ ] Relier les vrais agendas Google de l'équipe.
- [ ] Faire un **vrai petit paiement** de bout en bout, par Mobile Money puis par carte. Cela n'a jamais été testé en réel.

## Décisions déjà prises

- **Délai dépassé sans payer = paiement impossible**, même si la fenêtre est restée ouverte. Seule exception : le client a vraiment payé à temps, mais sa connexion a coupé.
- **Remboursement** : il se règle directement entre l'équipe et le client. Le site ne gère rien : il montre seulement le motif d'annulation d'un séjour payé, ou signale un paiement arrivé trop tard.
