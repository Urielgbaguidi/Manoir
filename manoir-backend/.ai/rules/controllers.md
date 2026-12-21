---
paths:
  - 'app/Http/Controllers/**'
---

# Controllers

## Services injectés, sans Actions, repositories ni événements métier
Interroger Eloquent directement dans les contrôleurs. Placer les règles métier dans les modèles et les services de `app/Services`, injectés par constructeur ou par méthode. Ne pas créer d'Actions, de repositories ni d'événements métier : appeler les services directement.

## Réponses JSON directes, sans API Resource
Répondre avec `response()->json()` et les modèles, sans API Resource. Un refus métier renvoie `['message' => '…']` en français, avec un code 422, 409, 403 ou 404.

## Identifiants résolus à la main
Recevoir l'identifiant en `string $id` et le résoudre avec `findOrFail`, sans route model binding. Côté client, filtrer d'abord sur l'utilisateur connecté, pour que la ressource d'un autre renvoie 404.

## Décisions prises sous verrou
Pour changer l'état d'une réservation, d'une prolongation ou d'un paiement, ouvrir `DB::transaction(…, attempts: 3)`, relire la ligne avec `lockForUpdate()` et revérifier son statut avant d'écrire. Envoyer mails et notifications après la transaction.

## Mails et notifications
Envoyer les mails métier par une méthode de `RequestMailer`, qui construit un `ManoirNotificationMail` et l'envoie avec `defer()`, sans file d'attente. Créer les notifications du site avec `ReservationNotificationService::sendOnce()`.
