---
paths:
  - 'app/Services/Payments/**'
---

# Payments

## Décisions prises sous verrou
Pour changer l'état d'une réservation, d'une prolongation ou d'un paiement, ouvrir `DB::transaction(…, attempts: 3)`, relire la ligne avec `lockForUpdate()` et revérifier son statut avant d'écrire. Envoyer mails et notifications après la transaction.

## Structure d'un prestataire de paiement
Un prestataire est une classe `XxxClient` qui implémente `PaymentGateway`, avec une `XxxTransaction` en `final readonly` qui implémente `ProviderTransaction`, ajoutée à `PaymentGateways`. Il ne fait que dialoguer avec son API : seul `PaymentService` change l'état d'un paiement.
