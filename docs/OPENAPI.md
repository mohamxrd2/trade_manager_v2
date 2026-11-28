# Documentation OpenAPI (Scramble)

La spécification OpenAPI de l'API est générée automatiquement à partir du code
(routes, validations, réponses) par [Scramble](https://scramble.dedoc.co).
Elle sert de source au client Dart de l'app mobile (`waelly_mobile`).

## Où la consulter

| Environnement | `/docs/api` (page) et `/docs/api.json` |
|---|---|
| local | ✅ |
| staging | ✅ |
| production | ❌ routes non déclarées (404) |
| autre (testing…) | ❌ 403 |

Réglage : `AppServiceProvider::API_DOCS_ENVIRONMENTS` et `register()` (basés sur
`config('app.env')`). Authentification documentée : `Authorization: Bearer <jeton>`.

## Générer `openapi.json` (pour le client Dart)

Depuis ce dépôt, en local :

```bash
php artisan scramble:export            # écrit ./openapi.json (non versionné, voir .gitignore)
# ou vers un autre chemin :
php artisan scramble:export --path=../../front-mobile/openapi/openapi.json
```

- Format : OpenAPI **3.1**.
- Les avertissements (« A validation rule could not be evaluated ») concernent des
  règles de validation calculées à l'exécution : la règle est ignorée, le reste de
  l'opération est documenté.
- Vérifier le résultat : `php artisan scramble:analyze`.
- Mémoire : la génération complète tient en ~115 Mo (CLI 128 Mo par défaut ;
  si besoin `php -d memory_limit=512M artisan scramble:export`).

## Générer le client Dart (dans `waelly_mobile`)

Après avoir copié `openapi.json` dans `waelly_mobile/openapi/`, au choix :

- **swagger_parser** (paquet Dart, gère OpenAPI 3.1) — dans `pubspec.yaml` (dev) puis
  `dart run swagger_parser` avec un `swagger_parser.yaml` pointant vers le fichier ;
- **openapi-generator** (générateur `dart-dio`) :
  `openapi-generator generate -i openapi/openapi.json -g dart-dio -o packages/waelly_api`.

Régénérer le client à chaque changement de l'API utilisé par l'app.

## Limites actuelles

Beaucoup de contrôleurs renvoient `response()->json([...])` sans API Resource : les
schémas de réponse sont déduits au mieux. Les nouveaux endpoints mobiles
(`/auth/token*`, `/sync/*`) utiliseront des FormRequest et des API Resources pour des
types précis.
