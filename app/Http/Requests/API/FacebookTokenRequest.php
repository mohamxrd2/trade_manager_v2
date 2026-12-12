<?php

namespace App\Http\Requests\API;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/auth/token/facebook — connexion de l'app mobile avec Facebook :
 * `access_token` (jeton d'accès classique, Android) OU `authentication_token`
 * (JWT « Limited Login » d'iOS), + le même appareil que POST /api/auth/token.
 */
class FacebookTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'access_token' => ['required_without:authentication_token', 'prohibits:authentication_token', 'nullable', 'string', 'max:4096'],
            'authentication_token' => ['required_without:access_token', 'nullable', 'string', 'max:8192'],
            'device_id' => ['required', 'uuid'],
            'device_name' => ['required', 'string', 'max:100'],
            'platform' => ['required', Rule::in(config('mobile.platforms'))],
            'app_version' => ['required', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+([+-][0-9A-Za-z.-]+)?$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'access_token.required_without' => 'Jeton Facebook manquant',
            'authentication_token.required_without' => 'Jeton Facebook manquant',
            'device_id.uuid' => 'Identifiant d\'appareil invalide (UUID attendu)',
            'platform.in' => 'Plateforme inconnue (android ou ios)',
            'app_version.regex' => 'Version de l\'app invalide (ex. 1.2.3)',
        ];
    }
}
