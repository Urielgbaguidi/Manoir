---
paths:
  - 'app/**'
  - 'tests/**'
---

# Paiements

## Paiement intégral après validation
Le client paie tout le séjour en une fois, seulement après la validation de sa demande. Il n'y a plus d'acompte : les colonnes `deposit_*` restent à 0. Le montant dû vaut `Reservation::amountDue()`, soit le prix du séjour moins ce qui est déjà encaissé.

## Délai strict
Passé `payment_deadline`, aucun nouveau paiement ne peut être lancé (`isPayable()`), et rouvrir la fenêtre de paiement ne prolonge pas le délai. Seule exception : un paiement envoyé avant l'heure limite (`PAIEMENT_EN_COURS`) retient encore les dates pendant `booking.payment_confirmation_minutes` (5 min). Son statut réel est ensuite relu chez le prestataire, et les dates ne restent jamais bloquées plus de `MAX_WAIT_MINUTES` (30 min) après l'heure limite.

## Le prestataire décide
Un paiement n'est réussi que si le prestataire le confirme, par un webhook dont la signature est vérifiée ou par la relecture de son API. Jamais sur la seule parole du navigateur. Un paiement n'échoue que si le prestataire le refuse : le client qui ferme la fenêtre sans payer garde une demande en attente qu'il peut reprendre. Un refus rend la réservation de nouveau payable avant l'heure limite.

## Argent reçu trop tard
Un paiement confirmé alors que la réservation ne peut plus l'accepter (délai passé et dates relouées, réservation annulée ou déjà payée) ne confirme rien. Il passe en `Payment::STATUS_TO_REFUND`, est noté au journal de sécurité, sort des recettes, et l'équipe rembourse hors du site. Une confirmation arrivée juste après l'heure limite confirme encore le séjour si les dates sont toujours libres.

## Agenda relu avant d'encaisser
La disponibilité est relue dans Google Agenda au moment du paiement : un appartement occupé entre-temps dans l'agenda refuse le paiement.

## Factures
Seul un paiement confirmé a une facture. Une prolongation payée met à jour la facture du séjour, avec une ligne par prolongation, au lieu d'en créer une nouvelle. Un client ne voit que ses propres factures.

## Clés des prestataires
Les clés restent dans le `.env`, lues par `config()`. Aucune clé secrète n'est envoyée au navigateur.
