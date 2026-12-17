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

    // Décision 7 — version minimale de l'app (en-tête X-App-Version). Vide :
    // pas de contrôle. En dessous : 426, sauf envoi des opérations en attente
    // et connexion (voir EnsureMinimumAppVersion).
    'min_app_version' => (string) env('MOBILE_MIN_APP_VERSION', ''),

    // Lien de la fiche de l'app dans le store, renvoyé avec le 426 selon
    // l'en-tête X-Platform : l'écran « Mise à jour obligatoire » de l'app
    // l'ouvre. Réglable sans nouvelle version de l'app (fiches créées à la
    // publication, étape J). Vide : l'app n'affiche pas le bouton.
    'store_urls' => [
        'android' => (string) env('MOBILE_STORE_URL_ANDROID', ''),
        'ios' => (string) env('MOBILE_STORE_URL_IOS', ''),
    ],
];
