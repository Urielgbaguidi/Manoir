---
paths:
  - 'app/Models/**'
---

# Models

## Statuts sans enum PHP, scopes classiques
Déclarer les statuts et types en constantes de classe sur le modèle, stockés dans une colonne `string`, sans enum PHP. Écrire les scopes en `scopeXxx()`, pas avec `#[Scope]`.
