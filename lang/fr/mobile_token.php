<?php

// Réponses 401 de l'app mobile (jeton Bearer) — voir App\Support\TokenRevocations.
return [
    'revoked' => 'Cet appareil a été déconnecté. Reconnectez-vous.',
    'expired' => 'Votre session a expiré. Reconnectez-vous.',
    // 426 — version de l'app inférieure à la version minimale (décision 7).
    'update_required' => 'Mettez à jour l’application pour continuer. Vos ventes en attente seront quand même envoyées.',
];
