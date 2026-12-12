<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Compte Waelly correspondant à une identité Google/Facebook — partagé par la
 * connexion sociale du web (SocialAuthController) et celle de l'app mobile
 * (POST /api/auth/token/google), pour que les deux se comportent pareil :
 *
 * - e-mail déjà connu → ce compte, relié au fournisseur s'il ne l'était pas ;
 * - membre d'une équipe → refusé (un membre se connecte uniquement par
 *   identifiant + code), exception 'member_social_login_blocked' ;
 * - sinon → nouveau compte propriétaire, e-mail vérifié (le fournisseur l'a vérifié).
 */
final class SocialAccounts
{
    public const MEMBER_BLOCKED = 'member_social_login_blocked';

    public static function resolve(string $provider, string $providerId, string $email, ?string $name, ?string $avatar): User
    {
        $user = User::where('email', $email)->first();

        if ($user && $user->isMember()) {
            throw new \RuntimeException(self::MEMBER_BLOCKED);
        }

        if ($user) {
            if (! $user->provider_id) {
                $user->update([
                    'provider' => $provider,
                    'provider_id' => $providerId,
                ]);
            }

            return $user;
        }

        return self::create($provider, $providerId, $email, $name, $avatar);
    }

    private static function create(string $provider, string $providerId, string $email, ?string $name, ?string $avatar): User
    {
        $nameParts = explode(' ', (string) $name, 2);
        $firstName = $nameParts[0] ?: 'User';
        $lastName = $nameParts[1] ?? 'Social';

        // Identifiant unique
        $baseUsername = Str::slug($firstName.'_'.$lastName);
        $username = $baseUsername;
        $counter = 1;

        while (User::where('username', $username)->exists()) {
            $username = $baseUsername.'_'.$counter;
            $counter++;
        }

        $user = User::create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'username' => $username,
            'email' => $email,
            // Mot de passe aléatoire (connexion par le fournisseur).
            'password' => Hash::make(Str::random(16)),
            'company_share' => 100.00,
            'profile_image' => $avatar,
            'provider' => $provider,
            'provider_id' => $providerId,
        ]);

        // L'email est déjà vérifié par le provider (Google/Facebook).
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }
}
