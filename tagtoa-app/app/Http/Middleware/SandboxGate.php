<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * TAGTOA — verrou de l'environnement SANDBOX (APP_ENV=staging).
 *
 * Le sandbox est un vrai site, joignable sur Internet, où l'on essaie des choses : il ne doit ni être indexé, ni être
 * ouvert à n'importe qui. En production (ou en local), ce middleware ne fait strictement rien.
 *
 *  - Identifiants : SANDBOX_USER + SANDBOX_PASSWORD_HASH (bcrypt, jamais le mot de passe en clair).
 *  - FERME PAR DÉFAUT : en staging sans identifiants configurés, tout est refusé (503) plutôt qu'ouvert.
 *  - Exemptés : `/up` (santé, lu par le déploiement) et les rappels (webhooks) des passerelles de paiement, qui
 *    ne peuvent pas saisir de mot de passe — ils restent protégés par leur propre signature.
 *  - Toute réponse porte `X-Robots-Tag: noindex` : aucun moteur de recherche n'indexe le sandbox.
 */
class SandboxGate
{
    /** Chemins joignables sans mot de passe (modèles de Request::is). */
    private const OUVERTS = ['up', 'pay/*/webhook'];

    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.env') !== 'staging') {
            return $next($request);
        }

        $reponse = $this->autorise($request) ?? $next($request);
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        return $reponse;
    }

    /** Une réponse de refus, ou null si la requête peut passer. */
    private function autorise(Request $request): ?Response
    {
        if ($request->is(...self::OUVERTS)) {
            return null;
        }

        $user = (string) config('sandbox.user');
        $hash = (string) config('sandbox.password_hash');
        if ($user === '' || $hash === '') {
            return response('Sandbox non configuré : définir SANDBOX_USER et SANDBOX_PASSWORD_HASH.', 503);
        }

        $ok = hash_equals($user, (string) $request->getUser())
            && is_string($request->getPassword()) && $request->getPassword() !== ''
            && password_verify($request->getPassword(), $hash);

        return $ok ? null : response('Accès réservé.', 401, ['WWW-Authenticate' => 'Basic realm="TAGTOA sandbox", charset="UTF-8"']);
    }
}
