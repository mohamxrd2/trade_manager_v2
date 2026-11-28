# Application mobile Waelly — décisions de référence

Décisions prises le 2026-11-27 après l'audit du backend (`back-end-api/trade_manager_v2`).
Elles s'appliquent à toutes les étapes suivantes (backend et app Flutter).
Toute dérogation doit être décidée explicitement et notée ici.

## Principes transverses

- Le web en production ne doit jamais changer de comportement : nouvelles routes plutôt que modification des anciennes, migrations **uniquement additives**.
- Une branche par étape, depuis `main`, tests SQLite **et** PostgreSQL.
- Dates : **stockées et échangées en UTC, au format ISO 8601 avec fuseau** (ex. `2026-11-27T14:05:00Z`). Le fuseau métier reste **Africa/Abidjan** pour l'instant (jour d'une vente, code `V-AAMMJJ-…`, « ma journée », filtres par date).

## 1. Stock insuffisant à la synchro — option C

La vente est **acceptée** même si le stock devient négatif, **marquée** (`stock_conflict`) et **signalée** (notification propriétaire/managers + liste « à régulariser »).
Pas de réglage par compte pour l'instant.

## 2. Codes de vente hors ligne — code provisoire (option 1)

- Le téléphone attribue un code provisoire unique (ex. `H-<appareil>-0007`) imprimé sur le ticket hors ligne.
- À la synchro, le serveur attribue le code officiel `V-AAMMJJ-NNNN` (numérotation inchangée).
- Le code provisoire est conservé (`offline_code`) et **reste cherchable** après la synchro (un client qui revient avec un ticket hors ligne doit être retrouvé).

## 3. Périmètre hors ligne

| Autorisé hors ligne | Interdit hors ligne |
|---|---|
| Ventes | Création / modification d'articles et variations |
| Dépenses | Toute suppression |
| Apports / retraits | Toute modification d'une opération ou d'un client existant |
| Création de client | |

Les permissions sont revérifiées à la synchro avec les droits **actuels** de l'utilisateur.

## 4. Durée hors ligne

Maximum **7 jours** entre la date de la vente (`occurred_at`) et sa réception.
Au-delà, la vente **n'est pas rejetée** : elle est enregistrée avec le statut **« à valider »** par le propriétaire.

## 5. Prix

Le serveur **garde le prix envoyé par le téléphone** (prix en vigueur au moment de la vente) et **signale l'écart** avec le prix catalogue au moment de la synchro (indicateur sur la ligne / l'opération).

## 6. Jetons d'accès (Sanctum)

- Durée de vie **90 jours, prolongée à l'usage** (expiration glissante).
- **5 appareils maximum par utilisateur.** Au 6e : l'appareil utilisé **le moins récemment** est déconnecté automatiquement (son jeton est supprimé) et la réponse de connexion le signale (`revoked_devices`). Se reconnecter depuis le même appareil (`device_id`) remplace son jeton sans compter un appareil de plus. *(Décidé le 2026-11-28.)*
- Pas de limite « un appareil par caissier ».
- Une erreur 401 ne supprime **jamais** les ventes en attente sur le téléphone : reconnexion puis synchro.

## 7. Ancienne version de l'app

En dessous de la version minimale (réponse **426**), l'app peut **encore envoyer ses ventes en attente** (`/sync/*` d'envoi), mais tout le reste est bloqué.

## 8. Routes

Réutiliser les routes métier existantes, plus deux nouveaux espaces :
- `/api/auth/token*` (connexion par jeton, appareils, renouvellement) ;
- `/api/sync/*` (envoi par lot, changements depuis, stock).

Pas de préfixe `/api/mobile/v1`.

## 9. Identifiant de l'app

`com.waelly.app` sur **Android et iOS**. Compte Apple Developer et projet Firebase : plus tard.

## 10. Notifications push — en dernier

- Destinataires : **propriétaire et managers**.
- Événements : stock bas, stock négatif après synchro, vente « à valider », nouvel appareil connecté.
- Envoi via une **file d'attente en base de données** (`QUEUE_CONNECTION=database` + worker).

## 11. Sécurité du téléphone

- Base locale **chiffrée** : oui.
- Verrouillage PIN / biométrie : **optionnel** (réglage utilisateur).
- Jeton stocké dans le stockage sécurisé du système (`flutter_secure_storage`).

## 12. Fuseau horaire

Africa/Abidjan pour la logique métier ; **toutes les dates en UTC ISO 8601 avec fuseau** dans la base et dans l'API.
