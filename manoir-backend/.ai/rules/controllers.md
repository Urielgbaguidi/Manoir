---
paths:
  - 'app/Http/Controllers/**'
---

# Controllers

## Déroulé d'une action
Valider avec la Form Request, retrouver la ressource, appeler l'Action, attraper ses exceptions métier, répondre en JSON. Les simples lectures (listes, détail, filtres) restent dans le contrôleur, avec Eloquent.

## Interdits
Pas de `DB::transaction()`, pas de `lockForUpdate()` et pas de `$request->validate()` dans un contrôleur.

## Validation
Chaque route qui reçoit des données a sa Form Request dans `app/Http/Requests/<Domaine>`, avec les messages en français dans `messages()`.

## Réponses JSON
- Répondre avec `response()->json()`, sans API Resource.
- Un refus renvoie `['message' => '…']` en français, avec le code qui convient : 422 (règle non respectée), 409 (état changé entre-temps), 403 (droit manquant), 404.
- Vérifier le `$hidden` d'un modèle avant de l'ajouter à une réponse.

## Identifiants
Recevoir l'identifiant en `string $id` et le résoudre avec `findOrFail`, sans route model binding. Côté client, partir de l'utilisateur connecté (`Reservation::where('user_id', Auth::id())->findOrFail($id)`) : la ressource d'un autre client renvoie 404.
