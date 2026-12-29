---
paths:
  - 'tests/**'
---

# Tests

## Noms
Nommer les tests en phrases françaises qui disent le comportement attendu (`test_un_client_ne_peut_pas_valider_une_demande`).

## Données
- Utiliser les appartements et catégories créés par les migrations, sans en recréer.
- Créer `User`, `StayExtension`, `Review` et `AdminInvitation` avec leur factory.
- Créer `Reservation` et `Payment` avec `Model::create()` dans une méthode d'aide de la classe de test (`creerDemande()`, `sejour()`).

## Requêtes
Se connecter avec `actingAsJwt()`. Ajouter `withIdempotencyKey()` sur les routes qui l'exigent.

## Simulations
- Ne jamais simuler une Action ni un modèle.
- Pour un mail, vérifier le destinataire, et le rendu avec `$mail->render()` quand la mise en forme compte.
