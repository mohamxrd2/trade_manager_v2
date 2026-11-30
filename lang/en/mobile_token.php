<?php

// 401 responses for the mobile app (Bearer token) — see App\Support\TokenRevocations.
return [
    'revoked' => 'This device was signed out. Please sign in again.',
    'expired' => 'Your session has expired. Please sign in again.',
    // 426 — app version below the minimum version (decision 7).
    'update_required' => 'Please update the app to continue. Your pending sales will still be sent.',
];
