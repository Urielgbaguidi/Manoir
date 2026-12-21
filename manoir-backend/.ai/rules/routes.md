---
paths:
  - routes/api.php
---

# Routes

## Limites de débit nommées
Déclarer un `RateLimiter::for()` nommé dans `AppServiceProvider` et l'appliquer avec `throttle:nom`, plutôt qu'une limite chiffrée dans la route.
