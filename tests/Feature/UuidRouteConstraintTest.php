<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| fix/uuid-404 — un identifiant qui n'est pas un UUID renvoie 404, jamais 500.
|
| Avant : GET /api/articles/abc passait jusqu'au contrôleur ; PostgreSQL
| rejetait « abc » pour une colonne uuid (SQLSTATE 22P02) → erreur 500
| (SQLite, lui, répondait 404). Désormais {id}, {article} et {client} sont
| contraints au format UUID dans routes/api.php : aucune route ne correspond.
|
| Les tests parcourent TOUTES les routes API concernées : une route ajoutée
| plus tard est couverte automatiquement.
|--------------------------------------------------------------------------
*/

const UUID_ROUTE_PARAMETERS = ['id', 'article', 'client'];

/** @return array<int, array{method: string, uri: string, action: string}> */
function uuidRoutes(): array
{
    $routes = [];

    /** @var RoutingRoute $route */
    foreach (app('router')->getRoutes() as $route) {
        if (!str_starts_with($route->uri(), 'api/')) {
            continue;
        }
        if (array_intersect($route->parameterNames(), UUID_ROUTE_PARAMETERS) === []) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[] = ['method' => $method, 'uri' => $route->uri(), 'action' => $route->getActionName()];
        }
    }

    return $routes;
}

function uriWith(string $uri, string $value): string
{
    return '/' . preg_replace('/\{(' . implode('|', UUID_ROUTE_PARAMETERS) . ')\}/', $value, $uri);
}

test('les routes à identifiant sont bien toutes trouvées (garde-fou du test lui-même)', function () {
    $routes = uuidRoutes();

    expect(count($routes))->toBeGreaterThanOrEqual(37);
    expect(collect($routes)->pluck('uri')->all())
        ->toContain('api/articles/{article}', 'api/clients/{client}', 'api/operations/{id}', 'api/team/{id}', 'api/invoices/{id}/download');
});

test('un identifiant non-UUID renvoie 404 sur toutes les routes concernées, connecté', function (string $badId) {
    $owner = new User(['first_name' => 'P', 'last_name' => 'O', 'username' => 'owner', 'email' => 'o@example.test']);
    $owner->id = (string) Str::uuid();

    $unexpected = [];
    foreach (uuidRoutes() as $route) {
        $response = $this->actingAs($owner)->json($route['method'], uriWith($route['uri'], $badId));

        if ($response->status() !== 404) {
            $unexpected[] = "{$route['method']} {$route['uri']} → {$response->status()}";
        }
    }

    expect($unexpected)->toBe([]);
})->with([
    'mot' => 'abc',
    'nombre' => '123',
    'UUID tronqué' => '9f2c4e1a-6b3d-4c8e-a1f0',
    'UUID avec suffixe' => '9f2c4e1a-6b3d-4c8e-a1f0-2d7b9e5c3a10x',
    '« all »' => 'all',
]);

test('un UUID valide (minuscules ou majuscules) mène toujours à la même route', function () {
    $routes = app('router')->getRoutes();

    foreach (uuidRoutes() as $route) {
        foreach ([(string) Str::uuid(), strtoupper((string) Str::uuid()), (string) Str::orderedUuid()] as $uuid) {
            $matched = $routes->match(Request::create(uriWith($route['uri'], $uuid), $route['method']));

            expect($matched->getActionName())->toBe($route['action'], "{$route['method']} {$route['uri']}");
        }
    }
});

test('les routes sans UUID ne sont pas touchées (me, code-barres, fournisseur, routes fixes)', function (string $method, string $uri, string $action) {
    $matched = app('router')->getRoutes()->match(Request::create($uri, $method));

    expect($matched->getActionName())->toEndWith($action);
})->with([
    ['DELETE', '/api/media/avatar/me', 'MediaController@destroy'],
    ['GET', '/api/barcodes/005264', 'BarcodeController@show'],
    ['GET', '/api/barcodes/3017620422003', 'BarcodeController@show'],
    ['GET', '/api/barcodes/ABC-123', 'BarcodeController@show'],
    ['GET', '/api/barcodes/LOT 42-b', 'BarcodeController@show'],
    ['GET', '/api/barcodes/REF/2026/007', 'BarcodeController@show'],
    ['GET', '/api/barcodes/9f2c4e1a-6b3d-4c8e-a1f0-2d7b9e5c3a10', 'BarcodeController@show'],
    ['POST', '/api/auth/facebook/exchange', 'SocialAuthController@exchangeCode'],
    ['DELETE', '/api/media/logo/me', 'MediaController@destroy'],
    ['GET', '/api/auth/google/redirect', 'SocialAuthController@redirectToProvider'],
    ['PUT', '/api/notifications/read-all', 'NotificationController@markAllAsRead'],
    ['GET', '/api/notifications/unread-count', 'NotificationController@unreadCount'],
    ['GET', '/api/clients/dropdown', 'ClientController@dropdown'],
    ['GET', '/api/invoices/dashboard', 'InvoiceController@dashboard'],
    ['GET', '/api/invoices/themes', 'InvoiceController@themes'],
    ['GET', '/api/team/roles', 'TeamController@roles'],
    ['GET', '/api/team/activity', 'TeamController@activity'],
]);

test('aucun autre paramètre de route n’est soumis au format UUID (codes, fournisseur, type, « me », fichiers)', function () {
    $uuidPattern = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
    $others = [];

    /** @var RoutingRoute $route */
    foreach (app('router')->getRoutes() as $route) {
        foreach ($route->parameterNames() as $parameter) {
            if (in_array($parameter, UUID_ROUTE_PARAMETERS, true)) {
                expect($route->wheres[$parameter] ?? null)->toBe($uuidPattern, "{$route->uri()} {{$parameter}}");

                continue;
            }

            $others[] = "{$route->uri()} {{$parameter}}";
            expect($route->wheres[$parameter] ?? null)->not->toBe($uuidPattern, "{$route->uri()} {{$parameter}}");
        }
    }

    // Les paramètres non-UUID connus sont bien là (la liste ne s'est pas vidée).
    expect($others)->toContain('api/barcodes/{code} {code}', 'api/media/{kind}/{ownerId} {ownerId}', 'api/auth/{provider}/redirect {provider}');

    // Code-barres : accepte tout (y compris « / »), jamais restreint aux UUID.
    $barcode = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/barcodes/{code}');
    expect($barcode->wheres['code'])->toBe('.+');
});
