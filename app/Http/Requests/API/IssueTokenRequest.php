<?php

namespace App\Http\Requests\API;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/auth/token — connexion de l'app mobile (un jeton par appareil).
 * Mêmes identifiants que POST /api/login : email (propriétaire) ou
 * identifiant (membre), dans `login`, `email` ou `username`.
 */
class IssueTokenRequest extends FormRequest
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
            'login' => ['required_without_all:email,username', 'nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            // Identifiant stable de l'installation, généré par l'app (UUID).
            'device_id' => ['required', 'uuid'],
            'device_name' => ['required', 'string', 'max:100'],
            'platform' => ['required', Rule::in(config('mobile.platforms'))],
            'app_version' => ['required', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+([+-][0-9A-Za-z.-]+)?$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'login.required_without_all' => 'L\'email ou nom d\'utilisateur est obligatoire',
            'password.required' => 'Le mot de passe est obligatoire',
            'device_id.uuid' => 'Identifiant d\'appareil invalide (UUID attendu)',
            'platform.in' => 'Plateforme inconnue (android ou ios)',
            'app_version.regex' => 'Version de l\'app invalide (ex. 1.2.3)',
        ];
    }

    public function loginIdentifier(): string
    {
        return (string) ($this->input('login') ?? $this->input('email') ?? $this->input('username'));
    }
}
