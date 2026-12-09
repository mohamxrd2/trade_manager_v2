# Règles du dépôt backend Waelly (trade_manager_v2)

## Bases de données et fichiers d'environnement — règles permanentes

Incident du 28/11/2026 : un test a redémarré l'application avec `APP_ENV=production`,
Laravel a chargé le fichier local `.env.production`, et son `DB_URL` a redirigé les tests
vers la base de **production** (Neon) : les tables `transactions`, `operations` et
`member_permissions` ont été supprimées (restaurées depuis Neon). Ces règles existent
pour que cela ne se reproduise jamais.

1. **Aucun fichier `.env.*` local ne contient d'accès à une base distante** (Neon, Render
   ou autre hébergeur). Les accès de production et de staging vivent uniquement dans les
   variables d'environnement de l'hébergeur. En local : uniquement des bases locales
   (`127.0.0.1` / `localhost`).
2. **Ne jamais lire `.env.production`** (ni `.env.staging`, `.env.neon`) : ni `cat`, ni `grep`,
   ni script, ni test. Pour savoir quelles variables existent, se référer à `.env.example`
   et `.env.staging.example`.
3. **Les tests ne chargent jamais d'autre fichier que `.env` et la configuration phpunit**
   (`phpunit.xml`, `phpunit.pgsql.xml`) :
   - jamais de `refreshApplication()` / `createApplication()` après avoir changé `APP_ENV`,
     jamais de `putenv('APP_ENV=…')` suivi d'un redémarrage de l'application ;
   - pour tester un comportement « en production », changer **uniquement la configuration**
     (`config(['app.env' => 'production'])`) et faire dépendre le code de `config('app.env')`.
4. **Ne pas affaiblir le garde-fou de `tests/TestCase.php`** : il vérifie la base
   *réellement connectée* pour toutes les connexions (SQLite `:memory:` ou base dont le nom
   finit par `_test`) et arrête toute la suite sinon. `phpunit*.xml` forcent `DB_URL` et
   `DATABASE_URL` à vide — ne pas retirer ces lignes.
5. Commandes interdites hors local (déjà bloquées par `AppServiceProvider`) :
   `migrate:fresh`, `db:wipe`, `db:seed`. Ne jamais écrire dans une base distante depuis
   ce poste.

## Serveur local

`PHP_CLI_SERVER_WORKERS=4 php artisan serve --host 0.0.0.0 --port 8000 --no-reload`

- **4 travailleurs** : un seul processus PHP sert une requête à la fois ; pendant une campagne de
  tests de bout en bout, les requêtes s'empilaient et des tests échouaient (« Failed to fetch »,
  2026-12-09) sans défaut du code.
- **`--no-reload` est obligatoire** : sans lui, Laravel ignore `PHP_CLI_SERVER_WORKERS` et démarre
  un seul travailleur (`ServeCommand::initialize`). Conséquence : une modification de `.env` exige
  de relancer le serveur à la main.
- `--host 0.0.0.0` : joignable depuis un téléphone ou un simulateur du réseau local.

## Tests

- SQLite : `php artisan test`
- PostgreSQL local (base `waelly_test`) : `php artisan test --configuration=phpunit.pgsql.xml`
- Toute branche est testée sur **les deux** avant d'être proposée.

## Migrations

Uniquement additives (pas de suppression ni de renommage de colonne/table utilisée par le
site en production). Vérifier le SQL avec `php artisan migrate --pretend` sur la base
locale avant de proposer une migration.
