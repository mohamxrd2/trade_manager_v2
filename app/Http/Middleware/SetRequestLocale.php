<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Langue de TOUTE requête (réponses, erreurs, 401 de l'app mobile compris) :
 * celle envoyée par le front (Accept-Language, fr ou en), sinon le FRANÇAIS
 * — langue par défaut de Waelly. Avant, seuls quelques contrôleurs la
 * réglaient ; ailleurs, la configuration (en) s'appliquait.
 */
class SetRequestLocale
{
    public const SUPPORTED = ['fr', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $header = trim((string) $request->headers->get('Accept-Language', ''));
        $locale = $header === '' ? 'fr' : ($request->getPreferredLanguage(self::SUPPORTED) ?? 'fr');
        app()->setLocale($locale);

        return $next($request);
    }
}
