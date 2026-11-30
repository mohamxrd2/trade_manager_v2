<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// App mobile — purge quotidienne des jetons expirés depuis plus de 24 h
// (expires_at dépassé : appareil inutilisé pendant 90 jours, ou jeton remplacé).
// Exécuté par `php artisan schedule:work` (programme « scheduler » de
// docker/supervisord.conf).
Schedule::command('sanctum:prune-expired --hours=24')->daily()->withoutOverlapping();

// App mobile — purge quotidienne des jetons révoqués notés pour répondre
// 401 TOKEN_REVOKED (App\Support\TokenRevocations) : au-delà de 90 jours,
// un jeton aurait de toute façon expiré, la ligne ne sert plus.
Artisan::command('tokens:prune-revoked {--days=90}', function () {
    $days = (int) $this->option('days');
    $deleted = \App\Support\TokenRevocations::prune($days);
    $this->info("{$deleted} révocation(s) de plus de {$days} jours supprimée(s).");
})->purpose('Supprime les révocations de jetons de plus de N jours (90 par défaut)');

Schedule::command('tokens:prune-revoked --days=90')->daily()->withoutOverlapping();

// App mobile — purge quotidienne des suppressions notées pour la synchro
// (App\Support\SyncTombstones) : au-delà de 90 jours, un téléphone qui n'a
// pas synchronisé refait une synchro complète.
Artisan::command('sync:prune-tombstones {--days=90}', function () {
    $days = (int) $this->option('days');
    $deleted = \App\Support\SyncTombstones::prune($days);
    $this->info("{$deleted} suppression(s) de plus de {$days} jours effacée(s).");
})->purpose('Efface les suppressions notées pour la synchro de plus de N jours (90 par défaut)');
Schedule::command('sync:prune-tombstones --days=90')->daily()->withoutOverlapping();
