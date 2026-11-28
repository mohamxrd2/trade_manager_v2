<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\RegisterRequest;
use App\Models\User;
use App\Services\AuthUserPayload;
use App\Services\VerificationCodes;
use App\Support\ActivityLogger;
use App\Support\SessionRevoker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    /**
     * Durée de validité du code de vérification (minutes).
     */
    private const CODE_TTL_MINUTES = VerificationCodes::TTL_MINUTES;

    /**
     * Nombre maximum de tentatives incorrectes avant invalidation du code.
     */
    private const MAX_ATTEMPTS = 5;

    /**
     * Step 1 de l'inscription : valide les données, génère un code à 5
     * chiffres, stocke l'inscription en attente (avec le mot de passe déjà
     * hashé) dans le cache, et envoie le code par email.
     *
     * Le compte User n'est PAS créé à cette étape — seulement après
     * vérification du code via verifyRegistration().
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $email = strtolower($request->email);
        $code = $this->generateCode();

        Cache::put($this->pendingRegistrationKey($email), [
            'mode' => 'register',
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'username' => $request->username,
            'company_share' => $request->company_share ?? 100.00,
            'profile_image' => $request->profile_image,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'code' => $code,
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES)->timestamp,
        ], now()->addMinutes(self::CODE_TTL_MINUTES + 5));

        $this->sendVerificationCode($request->email, $code, $request->first_name);

        return response()->json([
            'success' => true,
            'message' => 'Un code de vérification a été envoyé à votre adresse email.',
            'data' => [
                'email' => $request->email,
                'expires_in' => self::CODE_TTL_MINUTES * 60,
            ],
        ]);
    }

    /**
     * Step 2 de l'inscription : vérifie le code à 6 chiffres et crée
     * réellement le compte si tout correspond.
     */
    public function verifyRegistration(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string'],
        ]);

        $email = strtolower($request->email);
        $key = $this->pendingRegistrationKey($email);
        $pending = Cache::get($key);

        if (!$pending) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune inscription en attente pour cet email. Veuillez vous réinscrire.',
            ], 404);
        }

        if (now()->timestamp > $pending['expires_at']) {
            Cache::forget($key);

            return response()->json([
                'success' => false,
                'message' => 'Le code a expiré. Veuillez redemander un code.',
            ], 410);
        }

        if ($pending['attempts'] >= self::MAX_ATTEMPTS) {
            Cache::forget($key);

            return response()->json([
                'success' => false,
                'message' => 'Trop de tentatives incorrectes. Veuillez redemander un code.',
            ], 429);
        }

        if (!hash_equals($pending['code'], (string) $request->code)) {
            $pending['attempts']++;
            Cache::put($key, $pending, now()->addMinutes(self::CODE_TTL_MINUTES + 5));

            return response()->json([
                'success' => false,
                'message' => 'Code incorrect. ' . (self::MAX_ATTEMPTS - $pending['attempts']) . ' tentative(s) restante(s).',
            ], 422);
        }

        if (($pending['mode'] ?? 'register') === 'login_verification') {
            // Cas d'un compte déjà existant (créé avant l'ajout de cette
            // vérification, ou jamais vérifié) qui vient d'essayer de se
            // connecter : on le marque simplement comme vérifié.
            $user = User::find($pending['user_id']);

            if (!$user) {
                Cache::forget($key);

                return response()->json([
                    'success' => false,
                    'message' => 'Compte introuvable. Veuillez vous réinscrire.',
                ], 404);
            }
        } else {
            $user = User::create([
                'first_name' => $pending['first_name'],
                'last_name' => $pending['last_name'],
                'username' => $pending['username'],
                'company_share' => $pending['company_share'],
                'profile_image' => $pending['profile_image'],
                'email' => $pending['email'],
                'password' => $pending['password'],
            ]);
        }

        // email_verified_at n'est volontairement pas mass-assignable
        // (protection contre l'injection via un autre endpoint) : on le
        // fixe explicitement ici, seul point du code autorisé à le faire.
        $user->forceFill(['email_verified_at' => now()])->save();

        Cache::forget($key);

        // Connexion automatique après l'inscription (web : session). L'app
        // mobile n'a pas de session : elle demande ensuite un jeton via
        // POST /api/auth/token — pas de régénération possible ni nécessaire.
        Auth::guard('web')->login($user);

        // Régénération de la session pour la sécurité
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        // Même représentation que login et GET /api/user.
        return response()->json($this->userPayload($user), 201);
    }

    /**
     * Renvoie un nouveau code de vérification pour une inscription en attente.
     */
    public function resendRegistrationCode(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower($request->email);
        $key = $this->pendingRegistrationKey($email);
        $pending = Cache::get($key);

        if (!$pending) {
            return response()->json([
                'success' => false,
                'message' => 'Aucune inscription en attente pour cet email. Veuillez vous réinscrire.',
            ], 404);
        }

        $code = $this->generateCode();
        $pending['code'] = $code;
        $pending['attempts'] = 0;
        $pending['expires_at'] = now()->addMinutes(self::CODE_TTL_MINUTES)->timestamp;

        Cache::put($key, $pending, now()->addMinutes(self::CODE_TTL_MINUTES + 5));

        $this->sendVerificationCode($pending['email'], $code, $pending['first_name']);

        return response()->json([
            'success' => true,
            'message' => 'Un nouveau code de vérification a été envoyé.',
            'data' => [
                'email' => $pending['email'],
                'expires_in' => self::CODE_TTL_MINUTES * 60,
            ],
        ]);
    }

    /**
     * Génère un code de vérification à 6 chiffres (avec zéros non significatifs).
     */
    private function generateCode(): string
    {
        return VerificationCodes::generate();
    }

    /**
     * Envoie l'email de vérification APRÈS la réponse HTTP (afterResponse) :
     * l'inscription répond tout de suite au lieu d'attendre Resend (1 à 3 s).
     * Pas de worker de queue à faire tourner : le même process PHP-FPM
     * envoie le mail une fois la réponse partie. Un échec est journalisé ;
     * l'utilisateur peut redemander un code (« Renvoyer le code »).
     */
    private function sendVerificationCode(string $email, string $code, string $firstName): void
    {
        VerificationCodes::send($email, $code, $firstName);
    }

    /**
     * Clé de cache pour l'inscription en attente d'un email donné.
     */
    private function pendingRegistrationKey(string $email): string
    {
        return VerificationCodes::key($email);
    }

    /**
     * Login user
     */
    public function login(Request $request): JsonResponse
    {
        // Validation : accepter soit 'email', soit 'username', soit 'login'
        $request->validate([
            'login' => 'sometimes|string',
            'email' => 'sometimes|email',
            'username' => 'sometimes|string',
            'password' => 'required|string',
        ]);

        $password = $request->input('password');
        $remember = $request->boolean('remember', false);

        // Déterminer le champ de connexion (email ou username)
        // Priorité: login > email > username
        $loginField = $request->input('login') ?? $request->input('email') ?? $request->input('username');
        
        // Vérifier qu'au moins un champ de connexion est fourni
        if (!$loginField) {
            return response()->json(['message' => 'Email, username ou login requis'], 422);
        }
        
        // Chantier "Équipe" — 5 tentatives par identifiant+IP sur 15 minutes
        // avant verrouillage temporaire, qu'il s'agisse d'un propriétaire
        // (email) ou d'un membre (identifiant). Clé composite pour qu'un
        // attaquant changeant d'IP ne contourne pas la limite sur un
        // identifiant donné, et inversement.
        $rateLimitKey = 'login:' . strtolower($loginField) . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            return response()->json([
                'success' => false,
                'code' => 'TOO_MANY_ATTEMPTS',
                'message' => 'Trop de tentatives de connexion. Réessayez dans quelques minutes.',
                'retry_after' => RateLimiter::availableIn($rateLimitKey),
            ], 429);
        }

        // Vérifier si c'est un email ou un username
        $isEmail = filter_var($loginField, FILTER_VALIDATE_EMAIL);

        // Rechercher l'utilisateur par email ou username
        $user = null;
        if ($isEmail) {
            $user = User::where('email', $loginField)->first();
        } else {
            $user = User::where('username', $loginField)->first();
        }

        // Vérifier si l'utilisateur existe et si le mot de passe est correct
        if (!$user || !Hash::check($password, $user->password)) {
            // Décompte des 15 minutes posé au PREMIER échec seulement (Laravel
            // ne le ré-étend pas tant qu'il n'a pas expiré) — message
            // volontairement générique, jamais "email inconnu" vs "mot de
            // passe incorrect" (évite de révéler quels identifiants existent).
            RateLimiter::hit($rateLimitKey, 900);

            return response()->json(['message' => 'Identifiants invalides'], 401);
        }

        RateLimiter::clear($rateLimitKey);

        // Un membre suspendu est refusé IMMÉDIATEMENT, avant toute autre
        // vérification — jamais de message différent selon la raison
        // (sécurité : ne pas confirmer/infirmer l'existence du compte).
        if ($user->isMember() && $user->status === 'suspended') {
            return response()->json([
                'success' => false,
                'code' => 'ACCOUNT_SUSPENDED',
                'message' => 'Votre accès a été suspendu. Contactez le responsable.',
            ], 403);
        }

        // La vérification d'email ne concerne JAMAIS un membre (identifiant =
        // username, pas email — un membre peut même n'avoir aucun email) —
        // voir TeamService::createMemberAccount() qui pose déjà
        // email_verified_at=now() à la création, cette garde est une
        // seconde ligne de défense explicite.
        if ($user->isOwner() && !$user->email_verified_at) {
            return response()->json([
                'success' => false,
                'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Votre email n\'est pas vérifié. Un code de vérification vient de vous être envoyé.',
                'data' => VerificationCodes::startLoginVerification($user),
            ], 403);
        }

        // Connexion de l'utilisateur avec le guard 'web'
        Auth::guard('web')->login($user, $remember);

        // Régénération de la session pour la sécurité
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();

        if ($user->isMember()) {
            ActivityLogger::log($user->id, 'team.member_login');
        }

        // Même représentation que GET /api/user (permissions, my_day, champs
        // financiers masqués pour un caissier…).
        return response()->json($this->userPayload($user));
    }

    /**
     * Logout user
     */
    public function logout(Request $request): JsonResponse
    {
        // App mobile (Authorization: Bearer) : pas de session — on supprime
        // le jeton de cet appareil uniquement, les autres restent connectés.
        $token = SessionRevoker::currentTokenOf($request->user());
        if ($token) {
            $token->delete();
        }

        // Web (cookies) : comportement inchangé — déconnexion du guard 'web'
        // puis invalidation de la session.
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Déconnexion réussie']);
    }

    /**
     * Get authenticated user
     */
    public function user(Request $request): JsonResponse
    {
        // $request->user() et non Auth::guard('web') : la route est derrière
        // auth:sanctum, qui accepte la session web (cookies) ET un jeton
        // Bearer (app mobile). Pour le web, c'est le même utilisateur.
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Non authentifié'], 401);
        }

        return response()->json($this->userPayload($user));
    }

    /** Voir AuthUserPayload::for() (représentation partagée web / app mobile). */
    private function userPayload(User $user): array
    {
        return AuthUserPayload::for($user);
    }
}
