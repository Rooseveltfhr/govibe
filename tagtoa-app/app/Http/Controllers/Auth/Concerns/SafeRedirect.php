<?php

namespace App\Http\Controllers\Auth\Concerns;

use Illuminate\Http\Request;

/**
 * Où aller après la connexion — sans jamais quitter ce site.
 *
 * Le paramètre `redirect` vient de l'adresse (donc de n'importe qui). Sans
 * contrôle, un lien « tagtoa.com/login?redirect=https://site-pirate.example »
 * renvoie la personne, mot de passe tout juste saisi, vers une copie du site :
 * l'hameçonnage parfait, signé par notre propre domaine.
 */
trait SafeRedirect
{
    protected function safeRedirect(Request $request, string $default = '/tagtoa/home'): string
    {
        $cible = (string) $request->input('redirect', '');

        if ($cible === '' || preg_match('/[\x00-\x1F\\\\]/', $cible)) {
            return $default;
        }

        $partie = parse_url($cible);
        // Identifiants dans l'adresse (« https://nom@site ») : jamais légitime ici, et
        // c'est le déguisement classique d'un lien piégé. On refuse sans chercher plus loin.
        if ($partie === false || isset($partie['user']) || isset($partie['pass'])) {
            return $default;
        }

        // Adresse complète : acceptée seulement si c'est CE site (même hôte, http/https).
        if (isset($partie['scheme']) || isset($partie['host'])) {
            $memeHote = strcasecmp((string) ($partie['host'] ?? ''), $request->getHost()) === 0;
            $schemaOk = in_array(strtolower((string) ($partie['scheme'] ?? '')), ['http', 'https'], true);

            return ($memeHote && $schemaOk) ? $cible : $default;
        }

        // Chemin : un seul « / » au début. « //hote » est une adresse sans schéma.
        return (str_starts_with($cible, '/') && ! str_starts_with($cible, '//')) ? $cible : $default;
    }
}
