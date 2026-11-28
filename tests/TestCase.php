<?php

namespace Tests;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDO;
use WeakMap;

abstract class TestCase extends BaseTestCase
{
    /** @var WeakMap<Connection, true> connexions déjà protégées */
    private static ?WeakMap $protectedConnections = null;

    /** @var WeakMap<PDO, true> objets PDO déjà vérifiés */
    private static ?WeakMap $verifiedPdos = null;

    /**
     * Garde-fou exécuté avant CHAQUE test, puis à CHAQUE ouverture de
     * connexion pendant le test : les tests ne doivent JAMAIS toucher autre
     * chose qu'une base de test.
     *
     * On vérifie la connexion RÉELLE (driver et base effectivement connectés,
     * interrogés via le PDO), pour TOUTES les connexions, SQLite compris —
     * pas la configuration. Le 28/11/2026, une variable DB_URL chargée depuis
     * .env.production a redirigé la connexion nommée « sqlite » (config
     * :memory:) vers une vraie base PostgreSQL : l'ancien garde, qui lisait
     * la config et ignorait SQLite, n'a rien vu.
     *
     * Bases acceptées :
     * - SQLite en mémoire (:memory:) ou fichier dont le nom finit par _test ;
     * - PostgreSQL / MySQL dont la base courante finit par _test.
     * Tout le reste ARRÊTE IMMÉDIATEMENT toute la suite (exit), avant la
     * moindre requête du test.
     *
     * Les connexions ne sont jamais ouvertes par le garde lui-même (sauf la
     * connexion par défaut, au démarrage du test) : la vérification a lieu au
     * moment où Laravel se connecte réellement.
     *
     * Limite connue : les connexions créées APRÈS ce setUp sont repérées par
     * l'événement ConnectionEstablished ; un test qui ferait Event::fake()
     * sans exception pour cet événement les laisserait sans garde (aucun test
     * ne le fait aujourd'hui).
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->guardTestEnvironment();

        self::$protectedConnections = new WeakMap();
        self::$verifiedPdos = new WeakMap();

        // Toute connexion créée plus tard (beforeEach qui purge puis
        // reconnecte, DB::connection('autre'), …) est protégée dès sa création.
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event) {
            self::protect($event->connection);
        });

        // Connexions déjà créées pendant le démarrage de l'application.
        foreach (DB::getConnections() as $connection) {
            self::protect($connection);
        }

        // Connexion par défaut : vérifiée MAINTENANT (connexion réelle),
        // avant que le test ou son beforeEach n'exécute quoi que ce soit.
        $default = DB::connection();
        self::protect($default);
        self::verify($default);
    }

    /**
     * Protège une connexion SANS l'ouvrir (Laravel ne se connecte qu'à la
     * première requête ; certains tests vérifient justement qu'une route ne
     * touche jamais la base) :
     * - le connecteur paresseux est enveloppé : la vérification a lieu au
     *   moment exact de la connexion ;
     * - un rappel beforeExecuting vérifie le PDO avant chaque requête
     *   (une fois par objet PDO) — couvre aussi les reconnexions, qui
     *   remplacent le connecteur sans repasser par l'événement.
     */
    private static function protect(Connection $connection): void
    {
        if (isset(self::$protectedConnections[$connection])) {
            return;
        }
        self::$protectedConnections[$connection] = true;

        $raw = $connection->getRawPdo();
        if ($raw instanceof Closure) {
            $connection->setPdo(self::guardedConnector($connection, $raw));
        }

        $rawRead = $connection->getRawReadPdo();
        if ($rawRead instanceof Closure) {
            $connection->setReadPdo(self::guardedConnector($connection, $rawRead));
        }

        $connection->beforeExecuting(function ($query, $bindings, Connection $connection) {
            self::verify($connection);
        });
    }

    private static function guardedConnector(Connection $connection, Closure $connector): Closure
    {
        return function () use ($connection, $connector) {
            self::assertConfiguredForTests($connection);
            $pdo = $connector();
            self::assertConnectedToTestDatabase($connection, $pdo);

            return $pdo;
        };
    }

    /** Configuration effective puis base réellement connectée (lecture et écriture). */
    private static function verify(Connection $connection): void
    {
        self::assertConfiguredForTests($connection);
        self::assertConnectedToTestDatabase($connection, $connection->getPdo());

        if ($connection->getRawReadPdo() !== null) {
            self::assertConnectedToTestDatabase($connection, $connection->getReadPdo());
        }
    }

    /**
     * APP_ENV=testing et seul le fichier .env : jamais .env.production,
     * .env.staging… (Laravel charge .env.{APP_ENV} quand il existe — c'est
     * ainsi que le DB_URL de production est entré dans le processus). Et
     * aucune URL de base de données (phpunit*.xml les forcent à vide).
     */
    private function guardTestEnvironment(): void
    {
        $environment = $this->app->environment();
        $environmentFile = $this->app->environmentFile();

        if ($environment !== 'testing' || $environmentFile !== '.env') {
            self::abortSuite(
                "environnement \"{$environment}\" / fichier \"{$environmentFile}\" (attendu : testing / .env)."
            );
        }

        foreach (['DB_URL', 'DATABASE_URL'] as $variable) {
            if ((string) env($variable, '') !== '') {
                self::abortSuite("la variable {$variable} est définie (elle doit être vide pendant les tests).");
            }
        }
    }

    /**
     * Sans se connecter : configuration EFFECTIVE de la connexion (getConfig()
     * contient déjà le résultat de l'analyse d'un éventuel DB_URL). Une
     * mauvaise base est refusée avant d'ouvrir le moindre accès vers elle.
     */
    private static function assertConfiguredForTests(Connection $connection): void
    {
        $driver = (string) $connection->getConfig('driver');
        $database = (string) $connection->getConfig('database');

        $ok = $driver === 'sqlite'
            ? $database === ':memory:' || str_ends_with(pathinfo($database, PATHINFO_FILENAME), '_test')
            : str_ends_with($database, '_test');

        if (!$ok) {
            self::abortSuite(
                "connexion \"{$connection->getName()}\" configurée vers une base {$driver} \"" . basename($database) . '", '
                . 'qui n\'est pas une base de test (refusée avant connexion).'
            );
        }
    }

    /** Connexion réelle : driver et base effectivement ouverts (une fois par objet PDO). */
    private static function assertConnectedToTestDatabase(Connection $connection, PDO $pdo): void
    {
        if (isset(self::$verifiedPdos[$pdo])) {
            return;
        }

        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $name = (string) $connection->getName();

        $database = match ($driver) {
            // Fichier réellement ouvert pour la base « main » ('' = en mémoire).
            'sqlite' => (string) (collect($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC))
                ->firstWhere('name', 'main')['file'] ?? ''),
            'pgsql' => (string) $pdo->query('select current_database()')->fetchColumn(),
            'mysql', 'mariadb' => (string) $pdo->query('select database()')->fetchColumn(),
            default => null,
        };

        if ($database === null) {
            self::abortSuite("connexion \"{$name}\" : driver \"{$driver}\" non pris en charge par le garde-fou.");
        }

        $isTestDatabase = $driver === 'sqlite'
            ? $database === '' || str_ends_with(pathinfo($database, PATHINFO_FILENAME), '_test')
            : str_ends_with($database, '_test');

        if (!$isTestDatabase) {
            $shown = $database === '' ? ':memory:' : basename($database);

            self::abortSuite(
                "connexion \"{$name}\" réellement connectée à une base {$driver} \"{$shown}\", "
                . 'qui n\'est pas une base de test (:memory: ou nom finissant par _test).'
            );
        }

        self::$verifiedPdos[$pdo] = true;
    }

    /**
     * Arrête TOUTE la suite, pas seulement ce test : continuer exécuterait
     * les schémas des tests suivants (DROP/CREATE TABLE) sur la mauvaise base.
     */
    private static function abortSuite(string $reason): never
    {
        fwrite(STDERR, "\n🛑 ARRÊT DES TESTS — garde-fou base de données : {$reason}\n"
            . "   Aucune requête de test n'a été exécutée sur cette base.\n\n");

        exit(1);
    }
}
