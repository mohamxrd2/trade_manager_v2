<?php

use App\Providers\AppServiceProvider;
use Dedoc\Scramble\Scramble;

/*
|--------------------------------------------------------------------------
| feat/openapi-scramble — documentation OpenAPI (/docs/api, /docs/api.json)
| servie en local et en staging uniquement, JAMAIS en production.
|
| ⚠️ On change UNIQUEMENT la configuration (config(['app.env' => …])) :
| jamais de redémarrage de l'application, jamais de putenv('APP_ENV=…'),
| jamais de chargement d'un fichier .env.* — redémarrer en « production »
| charge .env.production, dont le DB_URL a redirigé les tests suivants vers
| une vraie base le 28/11/2026.
|--------------------------------------------------------------------------
*/

afterEach(function () {
    // Drapeau statique posé par Scramble::ignoreDefaultRoutes().
    Scramble::$defaultRoutesIgnored = false;
});

test('production : la documentation est refusée (403), page et JSON', function () {
    config(['app.env' => 'production']);

    $this->getJson('/docs/api.json')->assertForbidden();
    $this->get('/docs/api')->assertForbidden();
});

test('production : le fournisseur ne déclare pas les routes /docs/* (ignoreDefaultRoutes)', function () {
    config(['app.env' => 'production']);

    (new AppServiceProvider(app()))->register();

    expect(Scramble::$defaultRoutesIgnored)->toBeTrue();
});

test('hors production : le fournisseur laisse Scramble déclarer ses routes', function (string $environment) {
    config(['app.env' => $environment]);

    (new AppServiceProvider(app()))->register();

    expect(Scramble::$defaultRoutesIgnored)->toBeFalse();
})->with(['local', 'staging', 'testing']);

test('autre environnement que local/staging (ici « testing ») : 403', function () {
    expect(config('app.env'))->toBe('testing');

    $this->getJson('/docs/api.json')->assertForbidden();
});

test('staging : la spécification OpenAPI est servie, avec l’authentification Bearer', function () {
    config(['app.env' => 'staging']);
    // La génération complète dépasse 128 Mo dans le processus PHPUnit (déjà
    // chargé) ; en CLI elle tient en ~115 Mo, en staging PHP-FPM a 256 Mo.
    ini_set('memory_limit', '512M');

    $response = $this->getJson('/docs/api.json')->assertOk();

    expect($response->json('openapi'))->toStartWith('3.');
    expect($response->json('info.title'))->toBe('API Waelly');
    expect($response->json('components.securitySchemes.http'))->toBe(['type' => 'http', 'scheme' => 'bearer']);
    expect($response->json('paths'))->toHaveKeys(['/login', '/user', '/operations']);
});
