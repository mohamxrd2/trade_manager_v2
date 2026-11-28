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
