---
paths:
  - 'app/Services/Payments/**'
  - 'app/Services/PaymentProviders/**'
---
# Payments

## Prestataires

- Un prestataire ne fait que dialoguer avec son API. Seul `PaymentService` change l'état d'un paiement.
- La réponse de vérification d'un prestataire est une `XxxTransaction` en `final readonly` qui implémente `ProviderTransaction`.
