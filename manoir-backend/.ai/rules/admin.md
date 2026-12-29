---
paths:
  - 'app/Http/Controllers/Api/Admin/**'
---

# Admin

## Listes
Toute liste d'administration utilise `AdminTableRequest` : `sortColumn()` avec liste blanche, `likeTerm()` pour la recherche, `direction()`, puis `paginate($request->perPage())` avec `id` comme second tri.
