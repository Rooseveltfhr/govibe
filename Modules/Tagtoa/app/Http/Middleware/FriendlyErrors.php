<?php

namespace Modules\Tagtoa\App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * TAGTOA — une page d'erreur claire, aux couleurs de TAGTOA, pour les pages du module (F-4).
 *
 * Remplace UNIQUEMENT le 404 et le 429 HTML d'une route TAGTOA : le reste de l'application hôte garde ses propres pages, et les
 * réponses JSON / AJAX (sondage de statut, API) ne sont jamais touchées. Le message est le même pour « n'existe pas » et
 * « n'est pas à vous » — jamais de distinction qui aiderait à deviner des références.
 */
class FriendlyErrors
{
    public function handle(Request $request, Closure $next): Response
    {
        $reponse = $next($request);

        $statut = $reponse->getStatusCode();
        if (! in_array($statut, [404, 429], true) || $request->expectsJson() || $request->ajax()) {
            return $reponse;
        }

        $html = $reponse->headers->get('Content-Type');
        if ($html !== null && ! str_contains($html, 'text/html')) {
            return $reponse;
        }

        $retry = $reponse->headers->get('Retry-After');

        $page = response()->view('tagtoa::errors.'.$statut, ['retryAfter' => $retry], $statut);
        // On garde les en-têtes utiles de la réponse d'origine (Retry-After, limites de débit).
        foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'] as $nom) {
            if ($reponse->headers->has($nom)) {
                $page->headers->set($nom, $reponse->headers->get($nom));
            }
        }

        return $page;
    }
}
