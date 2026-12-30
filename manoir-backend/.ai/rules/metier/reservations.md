---
paths:
  - 'app/**'
  - 'tests/**'
---

# Réservations

## Cycle de vie
`EN_ATTENTE` (demande) → `VALIDEE_PAIEMENT_REQUIS` (validée par l'administration) → `PAIEMENT_EN_COURS` (paiement envoyé) → `SEJOUR_PAYE` → `LIBEREE` le jour du départ, automatiquement. Fins possibles : `REFUSEE` (administration), `ANNULEE` (client), `EXPIREE` (délai de paiement ou date d'arrivée dépassés). Ne jamais poser `CONFIRMEE` ni `REMBOURSEE` : ces statuts se lisent seulement. Les statuts vivants sont dans `Reservation::ACTIVE_STATUSES`, les terminés dans `Reservation::STATUTS_TERMINES`.

## Demande
- Envoyer une demande est gratuit et ne retient pas l'appartement : la disponibilité est revérifiée sous verrou à la validation.
- Arrivée aujourd'hui ou plus tard, départ après l'arrivée, de 1 à `booking.max_nights` nuits (90), de 1 à `booking.max_guests` voyageurs (10) quelle que soit la capacité affichée : l'administration tranche en validant.
- Un client n'a qu'une réservation vivante par appartement : une seconde demande répond 409 avec `existing_reservation_id` et le message de `duplicateRequestMessage()`. Cette vérification passe avant celle de la disponibilité.
- Une catégorie bloquée (`is_blocked`) n'accepte ni demande ni validation.
- Si l'appartement choisi est pris, la réponse liste les appartements libres de la même catégorie.

## Modification par le client
Seulement en `EN_ATTENTE`, relu sous verrou. Les nouvelles dates sont revérifiées sur le même appartement, le prix est recalculé, et l'administration n'est prévenue que si dates, voyageurs ou demandes spéciales ont changé.

## Validation par l'administration
Seulement en `EN_ATTENTE`. Une arrivée déjà passée fait expirer la demande. Si l'appartement demandé n'est plus libre, un autre appartement libre de la même catégorie est attribué, sauf en VIP où chaque appartement est unique. Toute la catégorie est verrouillée avant la vérification. Le délai de paiement vaut maintenant + `booking.hold_hours` (12 h), sans jamais dépasser la fin du jour d'arrivée.

## Refus par l'administration
Motif obligatoire, envoyé au client. Possible en `EN_ATTENTE`, `VALIDEE_PAIEMENT_REQUIS` ou `PAIEMENT_EN_COURS`, mais jamais pendant qu'un paiement est en cours de confirmation.

## Annulation par le client
- Seulement une réservation vivante, et jamais pendant la confirmation d'un paiement.
- Avant le séjour : possible jusqu'au jour d'arrivée inclus, refusée une fois l'arrivée passée.
- Séjour payé : motif obligatoire. Pendant le séjour, possible jusqu'à la veille du départ, et pas pendant le paiement d'une prolongation.
- L'annulation ferme les prolongations ouvertes, libère l'agenda Google et attribue un numéro de document `ANN-AAAA-00000`.
- Le site ne calcule ni ne promet aucun remboursement : l'équipe règle la suite directement avec le client.

## Disponibilité
Toujours passer par `Room::isAvailableForDates()` (ou `RoomCategory::availableRoomForDates()`), jamais par une requête écrite à la main. Un appartement est libre s'il est actif (`status = available`), sans blocage (`RoomBlock` : agenda Google, travaux, blocage manuel), sans réservation qui le retient (`holdingRoom` : séjour payé, ou paiement attendu avant l'heure limite) et sans nuits de prolongation retenues. Un séjour occupe les nuits de l'arrivée à la veille du départ : un client peut arriver le jour où un autre part.

## Rappel d'arrivée
Un séjour payé, réservé au moins 4 jours à l'avance, donne un seul rappel 2 jours avant l'arrivée, entre 9 h et 19 h (`reservations:remind-arrivals`). Aucun rappel si le paiement date du jour même : la confirmation vient de partir. WhatsApp complète le mail quand ses clés sont dans le `.env` ; une panne de WhatsApp ne bloque jamais le mail.

## Prix
Le prix d'une nuit est celui de l'appartement, sinon celui de sa catégorie (`Room::pricePerNight()`). Le montant vaut nuits × prix et se calcule toujours côté serveur, jamais à partir d'un montant envoyé par le navigateur.

## Statuts qui dépendent du temps
L'expiration des délais et la clôture des séjours terminés (`LIBEREE`) passent par la tâche planifiée et aussi à la lecture : appeler `Reservation::refreshTimeBasedStatuses()` (ou `expireIfPaymentDeadlinePassed()`) avant d'afficher ou de décider, pour rester juste même sans planificateur.

## Référence et historique
La référence affichée est `MN` + jour, mois et année de la demande (`Reservation::reference()`, ex. `MN281226`). Le client peut retirer de son historique une réservation terminée (`client_hidden_at`), jamais une réservation vivante ni un séjour payé dont le départ n'est pas passé. Rien n'est supprimé : factures et montants restent visibles par l'administration.

## Statut d'un appartement
Un appartement est « Actif » ou non : « Occupé » n'est jamais un statut. Un séjour payé ajoute seulement le repère « Occupé jusqu'au … ».
