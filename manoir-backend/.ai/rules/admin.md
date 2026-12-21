---
paths:
  - 'app/Http/Controllers/Api/Admin/**'
---

# Admin

## Listes d'administration avec AdminTableRequest
Pour toute liste, utiliser `AdminTableRequest` : `sortColumn()` avec liste blanche, `likeTerm()` pour la recherche, `direction()`, puis `paginate($request->perPage())` avec `id` comme second tri.
