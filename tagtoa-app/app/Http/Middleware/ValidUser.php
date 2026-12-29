<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `valid.user` (nom hérité de l'ancien hôte, que les routes du module utilisent).
 *
 * Un compte désactivé perd son accès À L'INSTANT, même avec une session ouverte :
 * on ne se contente pas de refuser la connexion, on referme aussi celles en cours.
 */
class ValidUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', __('Ce compte est désactivé.'));
        }

        return $next($request);
    }
}
