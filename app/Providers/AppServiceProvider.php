<?php

namespace App\Providers;

use App\Models\User;
use App\Models\Variation;
use App\Observers\VariationObserver;
use App\Support\Permissions;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Commandes destructrices qui ne doivent JAMAIS tourner ailleurs qu'en
     * local (migrate:fresh et db:wipe rasent tout le schéma ; db:seed
     * réinjecte des données de démo par-dessus des données réelles).
     */
    private const FORBIDDEN_OUTSIDE_LOCAL = ['migrate:fresh', 'db:wipe', 'db:seed'];

    /**
     * Environnements où la documentation OpenAPI (/docs/api, /docs/api.json)
     * est servie. Jamais en production.
     */
    public const API_DOCS_ENVIRONMENTS = ['local', 'staging'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Documentation OpenAPI (Scramble) : en production, les routes
        // /docs/* ne sont même pas déclarées (404). Fait dans register()
        // pour passer avant le boot du paquet, qui enregistre les routes.
        // config('app.env') (= APP_ENV, déjà chargée à ce stade) plutôt que
        // environment() : testable en changeant seulement la config.
        if (config('app.env') === 'production') {
            Scramble::ignoreDefaultRoutes();
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Variation::observe(VariationObserver::class);

        // Suppressions transmises à l'app mobile (étape D3, table sync_tombstones).
        foreach ([\App\Models\Article::class, Variation::class, \App\Models\Client::class, \App\Models\User::class] as $model) {
            $model::observe(\App\Observers\SyncTombstoneObserver::class);
        }

        $this->guardStagingDatabase();
        $this->guardDestructiveCommandsOutsideLocal();
        $this->registerPermissionGate();
        $this->configureApiDocs();
        $this->extendMobileTokensOnUse();

        // En production, forcer HTTPS si nécessaire
        if (env('APP_ENV') === 'production' && env('FORCE_HTTPS', false)) {
            URL::forceScheme('https');
        }

        // Configuration des cookies pour le développement local
        // En production, SameSite=None nécessite Secure=true (HTTPS)
        if (env('APP_ENV') === 'local') {
            // Pour le développement local, on peut utiliser 'lax' ou 'none'
            // 'lax' est plus sécurisé mais peut poser problème avec CORS
            // 'none' nécessite Secure=true qui nécessite HTTPS
            // On laisse la configuration par défaut dans config/session.php
        }
    }

    /**
     * Documentation OpenAPI : accès (seconde barrière après register()) et
     * schéma d'authentification Bearer (jeton Sanctum de l'app mobile) pour
     * que le client Dart généré envoie `Authorization: Bearer …`.
     */
    private function configureApiDocs(): void
    {
        Gate::define('viewApiDocs', fn (?User $user = null) => in_array(config('app.env'), self::API_DOCS_ENVIRONMENTS, true));

        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi) {
            $openApi->secure(SecurityScheme::http('bearer'));
        });
    }

    /**
     * App mobile — jetons « 90 jours prolongés à l'usage » : à chaque requête
     * authentifiée par jeton, l'échéance repart à config('mobile.token_lifetime_days')
     * (au plus une fois par config('mobile.token_extend_every_hours')), et la
     * dernière IP / version de l'app (en-tête X-App-Version) sont notées.
     * Sanctum enregistre le jeton juste après cet événement (last_used_at) :
     * une seule écriture. Les sessions web ne déclenchent pas cet événement.
     */
    private function extendMobileTokensOnUse(): void
    {
        Event::listen(TokenAuthenticated::class, function (TokenAuthenticated $event) {
            $token = $event->token;
            $lifetimeDays = (int) config('mobile.token_lifetime_days');
            $extendEvery = (int) config('mobile.token_extend_every_hours');

            if ($token->expires_at && $token->expires_at->lt(now()->addDays($lifetimeDays)->subHours($extendEvery))) {
                $token->expires_at = now()->addDays($lifetimeDays);
            }

            $request = request();
            $token->last_ip = $request->ip();

            $appVersion = (string) $request->header('X-App-Version', '');
            if ($appVersion !== '' && strlen($appVersion) <= 32 && preg_match('/^\d+\.\d+\.\d+([+-][0-9A-Za-z.-]+)?$/', $appVersion)) {
                $token->app_version = $appVersion;
            }
        });
    }

    /**
     * Chantier "Équipe" — point de vérification UNIQUE pour
     * `$user->can('xxx')`. IMPORTANT : ceci ne court-circuite JAMAIS les
     * abilities de Policy (ex. "view"/"delete"/"restore" sur
     * Transaction/Operation) — un bypass inconditionnel pour
     * `$user->isOwner()` autoriserait N'IMPORTE QUEL propriétaire (même
     * d'un AUTRE compte) à passer la vérification d'appartenance au compte
     * faite DANS la Policy, ce qui casserait l'isolation entre comptes
     * (régression constatée : un propriétaire intrus pouvait supprimer la
     * transaction d'un autre compte). Seule une chaîne de permission connue
     * (Permissions::ALL) est tranchée ICI, directement en true/false — et
     * Permissions::userHas() y traite déjà le propriétaire comme ayant
     * toujours tout (voir User::isOwner()). Pour toute autre ability, on
     * renvoie `null` pour laisser Laravel poursuivre sa résolution normale
     * (Policy correspondante, qui vérifie elle-même le compte ET la
     * permission — y compris pour le propriétaire).
     */
    private function registerPermissionGate(): void
    {
        Gate::before(function (User $user, string $ability) {
            if (in_array($ability, Permissions::ALL, true)) {
                return Permissions::userHas($user, $ability);
            }

            return null;
        });
    }

    /**
     * Arrêt immédiat si APP_ENV=staging mais que la base configurée n'est
     * PAS la base de staging attendue — filet de sécurité pour ne jamais
     * pointer "staging" vers la vraie base de production par erreur de
     * configuration (mauvaise variable d'environnement copiée/collée).
     *
     * STAGING_EXPECTED_DB_DATABASE permet de personnaliser le nom attendu ;
     * par défaut "waelly_staging" (celui documenté pour créer la base via
     * createdb — voir le guide de déploiement staging).
     */
    private function guardStagingDatabase(): void
    {
        if (!app()->environment('staging')) {
            return;
        }

        $expected = env('STAGING_EXPECTED_DB_DATABASE', 'waelly_staging');
        $actual = config('database.connections.pgsql.database');

        if ($actual !== $expected) {
            fwrite(STDERR, "\n🛑 ARRÊT : APP_ENV=staging mais DB_DATABASE=\"{$actual}\" ne correspond pas à la base de staging attendue (\"{$expected}\").\n");
            fwrite(STDERR, "   Ceci évite qu'une configuration staging mal copiée ne pointe vers la production.\n");
            fwrite(STDERR, "   Vérifiez DB_DATABASE dans .env.staging (ou STAGING_EXPECTED_DB_DATABASE si le nom est différent).\n\n");
            exit(1);
        }
    }

    /**
     * Bloque migrate:fresh / db:wipe / db:seed en dehors de APP_ENV=local,
     * avant même que la commande ne s'exécute (donc avant tout dégât).
     * Ces commandes ont leur propre ConfirmableTrait Laravel qui ne protège
     * QUE "production" par défaut — staging n'est pas couvert sans ceci.
     */
    private function guardDestructiveCommandsOutsideLocal(): void
    {
        Event::listen(function (CommandStarting $event) {
            if (!in_array($event->command, self::FORBIDDEN_OUTSIDE_LOCAL, true)) {
                return;
            }

            if (app()->environment('local')) {
                return;
            }

            $event->output->writeln("\n<error>🛑 \"{$event->command}\" est interdite en dehors de APP_ENV=local (environnement actuel : " . app()->environment() . ").</error>");
            $event->output->writeln('<error>   Cette commande efface ou réinjecte des données — jamais hors local.</error>');

            throw new \RuntimeException("Commande destructrice \"{$event->command}\" bloquée : APP_ENV doit être \"local\" (actuel : " . app()->environment() . ').');
        });
    }
}
