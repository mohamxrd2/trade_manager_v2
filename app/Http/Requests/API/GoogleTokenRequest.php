<?php

namespace App\Http\Requests\API;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/auth/token/google — connexion de l'app mobile avec Google :
 * l'ID token obtenu par l'app (google_sign_in) + le même appareil que
 * POST /api/auth/token.
 */
class GoogleTokenRequest extends FormRequest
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
            'id_token' => ['required', 'string', 'max:4096'],
            'device_id' => ['required', 'uuid'],
            'device_name' => ['required', 'string', 'max:100'],
            'platform' => ['required', Rule::in(config('mobile.platforms'))],
            'app_version' => ['required', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+([+-][0-9A-Za-z.-]+)?$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'id_token.required' => 'Jeton Google manquant',
            'device_id.uuid' => 'Identifiant d\'appareil invalide (UUID attendu)',
            'platform.in' => 'Plateforme inconnue (android ou ios)',
            'app_version.regex' => 'Version de l\'app invalide (ex. 1.2.3)',
        ];
    }
}
