---
paths:
  - routes/api.php
---

# Routes

## Limites de débit
Déclarer chaque limite avec un `RateLimiter::for()` nommé dans `AppServiceProvider`, et l'appliquer avec `throttle:nom`. Jamais de limite chiffrée dans la route (`throttle:5,10`).
