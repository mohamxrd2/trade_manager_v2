<?php

/*
|--------------------------------------------------------------------------
| Processus enfant du test de concurrence OperationCodeConcurrencyTest.
|--------------------------------------------------------------------------
| Usage : php operation-code-worker.php <user_id> <date> <clé_barrière>
|
| Démarre l'application (connexion PostgreSQL passée par l'environnement),
| attend la « barrière » (verrou consultatif tenu par le test), puis
| demande UN code d'opération et l'écrit sur la sortie standard.
| Refuse de tourner sur autre chose qu'une base PostgreSQL « *_test ».
*/

use App\Services\OperationCodeGenerator;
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

[, $userId, $date, $barrierKey] = $argv;

// Barrière : bloque tant que le test tient le verrou exclusif, puis tous
// les enfants repartent en même temps.
DB::select('select pg_advisory_lock_shared(?)', [(int) $barrierKey]);

try {
    echo OperationCodeGenerator::next($userId, 'sale', $date);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage());
    exit(1);
}
