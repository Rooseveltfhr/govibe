<?php

namespace Modules\Tagtoa\App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Tagtoa\App\Support\BusinessFeatures;
use Symfony\Component\HttpFoundation\Response;

/**
 * TAGTOA — une fonction réservée à certains métiers se refuse côté SERVEUR.
 *
 * `->middleware(RequireFeature::class.':tables')`. La barre latérale cache déjà
 * le lien ; ceci ferme l'URL tapée à la main ou gardée en favori.
 *
 * Le métier vient du commerce COURANT (Tenant::id()), jamais de la requête : un
 * paramètre `type=restaurant` envoyé par le client n'ouvre rien.
 *
 * Doit passer APRÈS RequireTenant (groupe du tableau de bord) : sans commerce
 * lisible, BusinessFeatures laisse passer — c'est RequireTenant qui ferme alors.
 */
class RequireFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (BusinessFeatures::currentAllows($feature)) {
            return $next($request);
        }

        $message = 'Cette fonction n\'est pas disponible pour le métier de ce commerce.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return redirect()->route('tagtoa.hub')->with('error', __($message));
    }
}
