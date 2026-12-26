<?php

/*
 * TAGTOA — fonctions globales exigées par le module.
 *
 * Le module a été écrit pour tourner sous nwidart/laravel-modules, qui fournit
 * `module_path()`. Cette application n'utilise pas nwidart (un paquet de plus à
 * maintenir pour rien : le module est une dépendance Composer ordinaire), donc
 * on offre ici la même fonction, résolue par Composer — jamais par un chemin
 * écrit en dur, qui casserait dès que le dossier change de place.
 */

if (! function_exists('module_path')) {
    /**
     * Chemin absolu d'un fichier d'un module (« Tagtoa » → paquet tagtoa/tagtoa).
     */
    function module_path(string $name, string $path = ''): string
    {
        $paquet = 'tagtoa/'.strtolower($name);
        $racine = \Composer\InstalledVersions::getInstallPath($paquet);

        if ($racine === null) {
            throw new \RuntimeException("Module « {$name} » introuvable (paquet {$paquet} non installé).");
        }

        return rtrim(realpath($racine) ?: $racine, '/').($path !== '' ? '/'.ltrim($path, '/') : '');
    }
}
