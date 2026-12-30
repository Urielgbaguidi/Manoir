---
paths:
  - 'app/**'
---

# App

## Logique d'un modèle
Une règle qui ne dépend que des données d'un modèle (disponibilité, prix, délai, droit d'annuler) est une méthode du modèle : `Room::isAvailableForDates()`, `Reservation::stayExtensionRefusal()`.

## Pas de repositories ni d'événements métier
Chaque effet d'une décision (mail, agenda, notification) est appelé explicitement dans l'Action.

## Mails métier
- Chaque mail métier est une méthode de `RequestMailer`, qui construit un `ManoirNotificationMail` et l'envoie avec `defer()`.
- Un libellé en gras (« Motif », « Message de l'équipe ») est un paragraphe `['label' => …, 'text' => …]`.
- Un mail ne part que si quelqu'un doit agir, ou apprendre une décision qu'il n'a pas prise lui-même. Exceptions voulues : le rappel de paiement et le rappel d'arrivée, une fois chacun.

## Notifications du site
Créer les notifications de l'espace client avec `ReservationNotificationService::sendOnce()`.

## Journal de sécurité
Tracer authentification, compte, droits et anomalies de paiement avec `SecurityLogger`, sous un nom `domaine.evenement` (`auth.reauthentication_failed`, `account.password_changed`). `Log::` est réservé aux pannes techniques.
