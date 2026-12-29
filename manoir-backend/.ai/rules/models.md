---
paths:
  - 'app/Models/**'
---

# Models

## Statuts
- Statuts et types sont stockés dans une colonne `string`, sans enum PHP.
- Un nouveau statut se déclare en constante de classe (`StayExtension::STATUS_PAID`, `Payment::STATUS_SUCCESS`).
- Pour `Reservation`, réutiliser exactement les valeurs existantes (`'EN_ATTENTE'`, `'SEJOUR_PAYE'`) et les listes `ACTIVE_STATUSES` et `STATUTS_TERMINES`.

## Scopes
Écrire les scopes en `scopeXxx()`, pas avec l'attribut `#[Scope]`.
