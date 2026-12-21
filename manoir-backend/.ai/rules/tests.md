---
paths:
  - 'tests/**'
---

# Tests

## Commentaires en français sans accents
Écrire les commentaires en français sans accents. Les textes vus par l'utilisateur gardent leurs accents.

## Noms et données de test
Nommer les tests en phrases françaises (`test_un_client_ne_peut_pas_…`). Utiliser les appartements créés par les migrations. Créer réservations et paiements avec `Model::create()` dans la classe de test, et les utilisateurs avec leur factory.

## Authentification et services externes en test
Se connecter avec `actingAsJwt()` et ajouter `withIdempotencyKey()` sur les routes qui l'exigent. Simuler les API externes avec `Http::fake()` et `Http::preventStrayRequests()`, sans mock des classes de l'application.
