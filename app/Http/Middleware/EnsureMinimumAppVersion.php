<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Décision 7 — version minimale de l'app mobile. En dessous (en-tête
 * X-App-Version), réponse 426 APP_UPDATE_REQUIRED, SAUF pour envoyer les
 * opérations en attente (POST /api/sync/operations) et pour se connecter ou
 * renouveler son jeton (une app à mettre à jour doit pouvoir se reconnecter
 * pour envoyer ses ventes).
 *
 * Inactif tant que MOBILE_MIN_APP_VERSION est vide, et sans effet sur le web
 * (qui n'envoie pas X-App-Version).
 */
class EnsureMinimumAppVersion
{
    /** Routes toujours permises à une app trop ancienne. */
    public const ALLOWED_ROUTES = ['sync.operations', 'auth.token', 'auth.token.google', 'auth.token.facebook', 'auth.token.refresh', 'auth.token.logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $minimum = (string) config('mobile.min_app_version', '');
        $version = (string) $request->header('X-App-Version', '');

        if ($minimum === '' || $version === '' || $request->routeIs(...self::ALLOWED_ROUTES)) {
            return $next($request);
        }

        if (!preg_match('/^\d+(\.\d+){0,3}$/', $version) || version_compare($version, $minimum, '<')) {
            return response()->json([
                'success' => false,
                'code' => 'APP_UPDATE_REQUIRED',
                'message' => __('mobile_token.update_required'),
                'min_version' => $minimum,
                // Fiche du store de la plateforme (X-Platform), null si inconnue.
                'store_url' => self::storeUrl((string) $request->header('X-Platform', '')),
            ], 426);
        }

        return $next($request);
    }

    private static function storeUrl(string $platform): ?string
    {
        $platform = strtolower($platform);
        if (!in_array($platform, config('mobile.platforms', []), true)) {
            return null;
        }
        $url = (string) config("mobile.store_urls.{$platform}", '');

        return str_starts_with($url, 'https://') ? $url : null;
    }
}
