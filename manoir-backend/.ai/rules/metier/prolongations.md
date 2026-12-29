---
paths:
  - 'app/**'
  - 'tests/**'
---

# Prolongations de séjour

## Qui peut demander
Les conditions sont dans `Reservation::stayExtensionRefusal()`, à appeler plutôt que de les réécrire :
- le séjour est payé ;
- le client a passé au moins une journée dans l'appartement ;
- le séjour n'est pas terminé ;
- aucune autre prolongation n'est en attente ou en paiement ;
- après une prolongation payée, la suivante se demande au plus tôt le lendemain. Une prolongation annulée ou refusée peut être redemandée le jour même.

## Demande
La nouvelle date de départ suit le départ actuel. La durée totale du séjour ne dépasse pas `booking.max_nights` (90). Les nuits ajoutées doivent être libres, et Google Agenda est relu à la demande, à la validation et au paiement. Le montant vaut nuits ajoutées × prix d'une nuit de l'appartement.

## Validation et paiement
L'administration valide, puis le client paie : aucun paiement n'est possible avant la validation. Le délai de paiement vaut maintenant + `booking.hold_hours` (12 h), sans dépasser la fin du jour de départ actuel. Les nuits ajoutées sont retenues jusqu'à cette heure limite. Une fois payée, la prolongation repousse `check_out` et ajoute une ligne à la facture du séjour.

## Refus, modification, annulation
- Refus par l'administration : motif obligatoire, envoyé au client.
- Le client modifie sa demande tant qu'elle est en attente, avec les mêmes règles que la demande.
- Il l'annule tant qu'elle n'est pas payée, même déjà validée. Une prolongation payée ou refusée ne s'annule plus.
