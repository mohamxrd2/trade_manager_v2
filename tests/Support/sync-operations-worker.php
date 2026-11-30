<?php

/*
|--------------------------------------------------------------------------
| Processus enfant du test de concurrence de SyncOperationsBatchTest.
|--------------------------------------------------------------------------
| Usage : php sync-operations-worker.php <user_id> <clé_barrière> <lot_json_base64>
|
| Démarre l'application (connexion PostgreSQL passée par l'environnement),
| se connecte en tant que <user_id>, attend la « barrière » (verrou
| consultatif tenu par le test), puis envoie le lot à
| SyncController::operations() — comme un téléphone qui synchronise — et
| écrit la réponse JSON sur la sortie standard.
| Refuse de tourner sur autre chose qu'une base PostgreSQL « *_test ».
*/

use App\Http\Controllers\API\SyncController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$connection = config('database.default');
$database = (string) config("database.connections.{$connection}.database");

if ($connection !== 'pgsql' || !str_ends_with($database, '_test')) {
    fwrite(STDERR, "Refus : base de test PostgreSQL « *_test » obligatoire.\n");
    exit(2);
}

[, $userId, $barrierKey, $batch] = $argv;

Auth::setUser(User::findOrFail($userId));

// Barrière : bloque tant que le test tient le verrou exclusif, puis tous
// les enfants repartent en même temps.
DB::select('select pg_advisory_lock_shared(?)', [(int) $barrierKey]);
DB::select('select pg_advisory_unlock_shared(?)', [(int) $barrierKey]);

try {
    $request = Request::create('/api/sync/operations', 'POST', json_decode(base64_decode($batch), true));
    $response = app(SyncController::class)->operations($request);
    echo $response->getContent();
    exit($response->getStatusCode() === 200 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage());
    exit(1);
}
