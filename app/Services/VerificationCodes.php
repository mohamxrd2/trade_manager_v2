<?php

namespace App\Services;

use App\Mail\RegistrationVerificationCode;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Codes de vérification d'e-mail à 6 chiffres (inscription, et connexion d'un
 * propriétaire dont l'e-mail n'est pas encore vérifié). Partagé par la
 * connexion web (AuthController) et la connexion de l'app mobile
 * (MobileTokenController) — logique déplacée telle quelle depuis AuthController.
 */
class VerificationCodes
{
    /** Durée de validité du code (minutes). */
    public const TTL_MINUTES = 10;

    /** Génère un code à 6 chiffres (avec zéros non significatifs). */
    public static function generate(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** Clé de cache de l'inscription (ou vérification) en attente pour un e-mail. */
    public static function key(string $email): string
    {
        return 'pending_registration:'.$email;
    }

    /**
     * Envoie l'email de vérification APRÈS la réponse HTTP (afterResponse) :
     * l'inscription répond tout de suite au lieu d'attendre Resend (1 à 3 s).
     * Pas de worker de queue à faire tourner : le même process PHP-FPM
     * envoie le mail une fois la réponse partie. Un échec est journalisé ;
     * l'utilisateur peut redemander un code (« Renvoyer le code »).
     */
    public static function send(string $email, string $code, string $firstName): void
    {
        dispatch(function () use ($email, $code, $firstName) {
            try {
                Mail::to($email)->send(new RegistrationVerificationCode($code, $firstName));
            } catch (\Throwable $e) {
                Log::error('Échec envoi email de vérification', [
                    'email' => $email,
                    'error' => $e->getMessage(),
                ]);
            }
        })->afterResponse();
    }

    /**
     * Propriétaire existant qui se connecte sans e-mail vérifié : nouveau code
     * en attente (mode login_verification, validé par POST /register/verify)
     * et envoi par e-mail. Renvoie les données de la réponse 403
     * EMAIL_NOT_VERIFIED.
     *
     * @return array{email: string, expires_in: int}
     */
    public static function startLoginVerification(User $user): array
    {
        $code = self::generate();

        Cache::put(self::key(strtolower($user->email)), [
            'mode' => 'login_verification',
            'user_id' => $user->id,
            'first_name' => $user->first_name,
            'email' => $user->email,
            'code' => $code,
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->timestamp,
        ], now()->addMinutes(self::TTL_MINUTES + 5));

        self::send($user->email, $code, $user->first_name);

        return [
            'email' => $user->email,
            'expires_in' => self::TTL_MINUTES * 60,
        ];
    }
}
