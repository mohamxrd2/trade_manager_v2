<?php

use App\Services\OperationCodeGenerator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| fix/operation-counter-pg-race — générateur de codes V-AAMMJJ-NNNN.
|
| Avant : quand deux requêtes créaient en même temps la PREMIÈRE opération
| du jour d'un compte, la perdante prenait une violation d'unicité sur
| operation_counters puis relisait la ligne… dans une transaction que
| PostgreSQL venait d'annuler (SQLSTATE 25P02) → erreur 500.
| Après : INSERT … ON CONFLICT DO NOTHING, puis lecture verrouillée.
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    Schema::dropIfExists('operation_counters');
    Schema::create('operation_counters', function (Blueprint $table) {
        $table->id();
        $table->uuid('user_id');
        $table->string('prefix', 1);
        $table->date('day');
        $table->unsignedInteger('last_value')->default(0);
        $table->timestamps();
        $table->unique(['user_id', 'prefix', 'day']);
    });
});

test('codes séquentiels par compte, par type et par jour', function () {
    $a = (string) Str::uuid();
    $b = (string) Str::uuid();

    expect(OperationCodeGenerator::next($a, 'sale', '2026-11-27'))->toBe('V-261127-0001');
    expect(OperationCodeGenerator::next($a, 'sale', '2026-11-27'))->toBe('V-261127-0002');
    expect(OperationCodeGenerator::next($a, 'expense', '2026-11-27'))->toBe('D-261127-0001');
    expect(OperationCodeGenerator::next($a, 'sale', '2026-11-28'))->toBe('V-261128-0001');
    expect(OperationCodeGenerator::next($b, 'sale', '2026-11-27'))->toBe('V-261127-0001');
    expect(OperationCodeGenerator::next($a, 'sale', '2026-11-27'))->toBe('V-261127-0003');

    expect(DB::table('operation_counters')->count())->toBe(4);
    expect(DB::table('operation_counters')->whereNotNull('created_at')->whereNotNull('updated_at')->count())->toBe(4);
});

test('le jour du code est celui d’Abidjan, quel que soit le fuseau de la date reçue', function () {
    $user = (string) Str::uuid();

    // 23h30 à New York = 04h30 le lendemain à Abidjan (UTC+0).
    expect(OperationCodeGenerator::next($user, 'sale', '2026-11-27T23:30:00-05:00'))->toBe('V-261128-0001');
    expect(OperationCodeGenerator::next($user, 'sale', '2026-11-28T00:10:00Z'))->toBe('V-261128-0002');
});

test('fonctionne dans une transaction déjà ouverte (cas de POST /api/operations)', function () {
    $user = (string) Str::uuid();

    $codes = DB::transaction(fn () => [
        OperationCodeGenerator::next($user, 'sale', '2026-11-27'),
        OperationCodeGenerator::next($user, 'sale', '2026-11-27'),
    ]);

    expect($codes)->toBe(['V-261127-0001', 'V-261127-0002']);
});

test('PostgreSQL : 8 processus demandent en même temps la première vente du jour → 8 codes distincts, aucune erreur', function () {
    $user = (string) Str::uuid();
    $barrierKey = random_int(1_000_000, 9_999_999);
    $workers = 8;

    $pgsql = config('database.connections.pgsql');
    $env = array_merge(getenv(), [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => (string) $pgsql['host'],
        'DB_PORT' => (string) $pgsql['port'],
        'DB_DATABASE' => (string) $pgsql['database'],
        'DB_USERNAME' => (string) $pgsql['username'],
        'DB_PASSWORD' => (string) $pgsql['password'],
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
    ]);

    $runRound = function () use ($user, $barrierKey, $workers, $env): array {
        DB::select('select pg_advisory_lock(?)', [$barrierKey]);

        $processes = [];
        for ($i = 0; $i < $workers; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=' . (E_ALL & ~E_DEPRECATED), base_path('tests/Support/operation-code-worker.php'), $user, '2026-11-27', (string) $barrierKey],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $env
            );
            $processes[] = [$process, $pipes];
        }

        // Attendre que tous les enfants soient bloqués sur la barrière.
        $deadline = microtime(true) + 30;
        do {
            usleep(50_000);
            $waiting = DB::selectOne(
                "select count(*) as n from pg_locks where locktype = 'advisory' and objid = ? and not granted",
                [$barrierKey]
            )->n;
        } while ($waiting < $workers && microtime(true) < $deadline);

        expect((int) $waiting)->toBe($workers);

        DB::select('select pg_advisory_unlock(?)', [$barrierKey]);

        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $results[] = ['exit' => proc_close($process), 'code' => trim($stdout), 'error' => trim($stderr)];
            // (avertissements « Deprecated » de PHP 8.5 envoyés sur stderr, ignorés)
        }

        return $results;
    };

    // 1re vague : la ligne du compteur n'existe pas encore (cas du bug).
    $first = $runRound();
    expect(collect($first)->where('exit', '!=', 0)->pluck('error')->all())->toBe([]);

    // 2e vague : la ligne existe, les verrous doivent sérialiser proprement.
    $second = $runRound();
    expect(collect($second)->where('exit', '!=', 0)->pluck('error')->all())->toBe([]);

    $codes = collect($first)->merge($second)->pluck('code')->sort()->values()->all();
    $expected = array_map(fn ($n) => sprintf('V-261127-%04d', $n), range(1, 16));

    expect($codes)->toBe($expected);
    expect(DB::table('operation_counters')->where('user_id', $user)->value('last_value'))->toBe(16);
})->skip(fn () => config('database.default') !== 'pgsql', 'Concurrence réelle : PostgreSQL uniquement.');
