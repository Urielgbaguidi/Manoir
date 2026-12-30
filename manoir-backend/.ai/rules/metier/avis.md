---
paths:
  - 'app/**'
  - 'tests/**'
---

# Avis clients

## Qui peut donner un avis
Seulement le client d'un séjour payé, dès le jour de l'arrivée : pendant le séjour ou après le départ (statut `LIBEREE`). Un seul avis par séjour.

## Modification
Le client modifie son avis seulement pendant son séjour. Dès que le séjour est terminé (jour du départ), l'avis donné est définitif, mais un client qui n'en a pas encore donné peut toujours le faire. `Reservation::canBeReviewed()`, exposé au site par `can_review`, dit s'il peut donner ou modifier son avis maintenant.

## Validation
La note et le commentaire sont validés.

## Publication
La page d'un appartement affiche les avis visibles et leur moyenne. L'administration peut masquer un avis puis le republier ; un client ne peut pas modérer. Un avis n'envoie aucun mail.
