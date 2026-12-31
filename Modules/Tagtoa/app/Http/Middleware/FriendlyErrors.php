<?php

namespace Modules\Tagtoa\App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * TAGTOA — une page d'erreur claire, aux couleurs de TAGTOA, pour les pages du module (F-4).
 *
 * Remplace UNIQUEMENT le 404 et le 429 HTML d'une route TAGTOA produits par le gestionnaire d'exceptions (jamais une page d'erreur voulue par un contrôleur) : le reste de l'application hôte garde ses propres pages, et les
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

        // Seules les réponses fabriquées par le gestionnaire d'exceptions (abort(404), modèle introuvable, 429) portent l'exception ; une
        // page 404 VOULUE par un contrôleur (ex. la page neutre de l'hôtel, avec ses propres en-têtes noindex/no-referrer) n'en porte pas
        // et reste telle quelle. Sans cette propriété (hôte plus ancien), on ne remplace rien : le comportement sûr.
        if (! (property_exists($reponse, 'exception') && $reponse->exception instanceof \Throwable)) {
            return $reponse;
        }

        $html = $reponse->headers->get('Content-Type');
        if ($html !== null && ! str_contains($html, 'text/html')) {
            return $reponse;
        }

        $page = response()->view('tagtoa::errors.'.$statut, [], $statut);
        // On garde les en-têtes utiles de la réponse d'origine (Retry-After, limites de débit).
        foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'] as $nom) {
            if ($reponse->headers->has($nom)) {
                $page->headers->set($nom, $reponse->headers->get($nom));
            }
        }

        return $page;
    }
}
