---
paths:
  - 'app/Services/**'
---

# Services

## Mails et notifications
Envoyer les mails métier par une méthode de `RequestMailer`, qui construit un `ManoirNotificationMail` et l'envoie avec `defer()`, sans file d'attente. Créer les notifications du site avec `ReservationNotificationService::sendOnce()`.

## Journal de sécurité
Tracer les événements d'authentification, de compte, de droits et les anomalies de paiement avec `SecurityLogger`, sous un nom `domaine.evenement`. Réserver `Log::` aux pannes techniques.
