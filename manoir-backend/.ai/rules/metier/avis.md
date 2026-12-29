---
paths:
  - 'app/**'
  - 'tests/**'
---

# Avis clients

## Qui peut donner un avis
Seulement le client d'un séjour réellement effectué : statut `LIBEREE` et arrivée passée (`Reservation::canBeReviewed()`, exposé au site par `can_review`). Un seul avis par séjour : un second envoi modifie le premier. La note et le commentaire sont validés.

## Publication
La page d'un appartement affiche les avis visibles et leur moyenne. L'administration peut masquer un avis puis le republier ; un client ne peut pas modérer. Un avis n'envoie aucun mail.
