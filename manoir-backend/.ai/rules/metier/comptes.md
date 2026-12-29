---
paths:
  - 'app/**'
  - 'tests/**'
---

# Comptes et administration

## Accès à l'espace client
L'adresse e-mail doit être confirmée avant d'accéder à l'espace client ou de faire une demande. Un client sans téléphone est bloqué jusqu'à ce qu'il le renseigne, contrairement aux administrateurs. L'adresse e-mail d'un compte ne se modifie jamais. Une adresse liée à un compte Google ne peut pas servir à une inscription par mot de passe, et Google doit avoir vérifié l'adresse.

## Comptes jamais supprimés
Aucun compte n'est supprimé, ni par l'administration (policy) ni par le code (le modèle le refuse).

## Double authentification et sessions
- La double authentification est obligatoire pour les administrateurs, qui ne peuvent pas la désactiver. Un client peut la désactiver.
- Un code ne se rejoue pas, et un code de secours ne sert qu'une fois.
- Les actions sensibles (activer la double authentification, changer de mot de passe) demandent le mot de passe actuel, quand le compte en a un. Un compte créé avec Google n'en a pas.
- Changer de mot de passe déconnecte les autres appareils. Le client voit ses sessions par appareil et peut les révoquer.

## Rôles
Seul le super administrateur nomme ou retire un administrateur, et il ne peut pas lui-même être rétrogradé. Un administrateur ordinaire modifie les clients, pas les autres administrateurs. Chaque changement de rôle est noté au journal de sécurité.

## Limites contre les abus
Les limites sont nommées dans `AppServiceProvider`. Pour les réservations : 5 demandes par minute et par client, 20 demandes créées par jour (les refus ne comptent pas), 10 modifications ou annulations par minute.
