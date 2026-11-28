<?php

namespace App\Http\Middleware;

use App\Support\SessionRevoker;
use App\Support\TokenRevocations;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Défense en profondeur : un membre suspendu voit toutes ses sessions et
 * tous ses jetons révoqués au moment de la suspension (voir
 * TeamController::suspend()), donc une requête suivante échoue normalement
 * déjà à l'authentification. Ce middleware couvre le cas où un accès
 * resterait valide malgré tout (ex. course entre la révocation et une
 * requête déjà en vol) — toujours appliqué après `auth:sanctum`.
 *
 * Fonctionne pour les deux modes de connexion :
 * - session web (cookies) : déconnexion + invalidation de la session ;
 * - jeton Bearer (app mobile) : pas de session — le jeton est supprimé.
 */
class EnsureMemberActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status === 'suspended') {
            $token = SessionRevoker::currentTokenOf($user);

            if ($token) {
                TokenRevocations::record([$token], $user->id, TokenRevocations::MEMBER_SUSPENDED);
                $token->delete();
            }

            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
            }

            abort(403, 'Votre accès a été suspendu. Contactez le responsable.');
        }

        return $next($request);
    }
}
