<?php

/*
|--------------------------------------------------------------------------
| Application mobile Waelly — voir docs/MOBILE-DECISIONS.md
|--------------------------------------------------------------------------
*/

return [
    // Jetons d'accès (Sanctum) : durée de vie glissante (prolongée à l'usage).
    'token_lifetime_days' => (int) env('MOBILE_TOKEN_LIFETIME_DAYS', 90),

    // Prolongation au plus une fois par période (évite une écriture
    // supplémentaire à chaque requête ; last_used_at, lui, est mis à jour
    // par Sanctum à chaque requête).
    'token_extend_every_hours' => 24,

    // Appareils connectés par utilisateur. Au-delà, l'appareil utilisé le
    // moins récemment est déconnecté (voir MobileTokenController::issue()).
    'max_devices' => (int) env('MOBILE_MAX_DEVICES', 5),

    'platforms' => ['android', 'ios'],
];
