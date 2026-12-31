<?php

namespace Modules\Tagtoa\App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * TAGTOA — en-têtes de sécurité sur chaque réponse du module (F-4).
 *
 * L'application GOVIBE en pose déjà (EntetesSecurite) ; le module, lui, tourne aussi dans l'application hôte, qui n'en pose pas forcément.
 * Chaque en-tête n'est écrit que s'il est ABSENT : jamais d'écrasement d'une consigne déjà posée plus haut.
 *
 * Volontairement SANS `script-src` : les pages TAGTOA utilisent des scripts et styles en ligne ; une politique de scripts stricte les
 * casserait toutes. On pose donc le sous-ensemble sûr de la CSP (cadres, base, objets) — il ferme le clickjacking, l'injection de
 * <base> et les plugins sans rien casser. La politique de scripts viendra après un audit des scripts en ligne.
 *
 * HSTS : désactivé par défaut (TAGTOA_HSTS_DAYS=0). Posé trop tôt il rend le domaine inaccessible en clair pour des mois, y compris
 * pendant un incident de certificat ; à n'activer qu'une fois TOUT le site vérifié en HTTPS, et jamais avec includeSubDomains.
 */
class SecurityHeaders
{
    /**
     * Pages du parcours CLIENT qu'un commerçant peut intégrer sur son propre site (code « <iframe> » fourni par la page du menu), avec
     * les pages où le client arrive en les suivant (suivi, paiement). Pour elles — et elles seules — on ne pose NI X-Frame-Options NI
     * frame-ancestors : sinon chaque iframe déjà collée sur un site externe devient une page blanche. Tout le reste (tableaux de bord
     * compris, la vraie cible du clickjacking) reste interdit de cadre hors du site.
     */
    public const EMBEDDABLE = [
        'tagtoa.menu.show', 'tagtoa.menu.track', 'tagtoa.pay.order', 'tagtoa.pay.show', 'tagtoa.pay.checkout', 'tagtoa.pay.result',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $reponse = $next($request);
        $h = $reponse->headers;

        $poser = function (string $nom, string $valeur) use ($h) {
            if (! $h->has($nom)) {
                $h->set($nom, $valeur);
            }
        };

        $poser('X-Content-Type-Options', 'nosniff');
        $poser('Referrer-Policy', 'strict-origin-when-cross-origin');
        $integrable = in_array($request->route()?->getName(), self::EMBEDDABLE, true);
        if (! $integrable) {
            $poser('X-Frame-Options', 'SAMEORIGIN');
        }
        // Capteurs que TAGTOA n'utilise pas : désactivés. La caméra reste permise à l'origine (scan QR/NFC du point de vente) ;
        // le paiement reste permis (Payment Request).
        $poser('Permissions-Policy', 'geolocation=(), microphone=(), camera=(self), payment=(self), usb=(), bluetooth=()');
        $poser('Content-Security-Policy', "object-src 'none'; base-uri 'self'".($integrable ? '' : "; frame-ancestors 'self'"));

        $jours = (int) config('tagtoa.hsts_days', 0);
        if ($jours > 0 && $request->secure()) {
            $poser('Strict-Transport-Security', 'max-age='.($jours * 86400));
        }

        return $reponse;
    }
}
