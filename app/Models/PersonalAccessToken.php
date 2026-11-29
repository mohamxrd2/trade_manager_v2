<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    use HasUuids;
    
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'personal_access_tokens';
    
    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'abilities' => 'json',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /**
     * Comme Sanctum, mais un identifiant qui n'est pas un UUID (« 0|… »,
     * « abc|… », texte quelconque) désigne un jeton inconnu : null, donc 401
     * TOKEN_EXPIRED. Sans ce contrôle, PostgreSQL refuse la requête
     * (« invalid input syntax for type uuid ») et l'API répond 500.
     */
    public static function findToken($token)
    {
        if (! is_string($token) || ! str_contains($token, '|')) {
            return parent::findToken($token);
        }

        [$id] = explode('|', $token, 2);

        return Str::isUuid($id) ? parent::findToken($token) : null;
    }
}