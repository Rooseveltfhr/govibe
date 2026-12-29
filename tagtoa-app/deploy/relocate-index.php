<?php

/**
 * TAGTOA — réécrit le index.php du dossier web pour qu'il suive le lien `current` à CHAQUE requête.
 *
 * Usage : php relocate-index.php /chemin/public_html/index.php
 *
 * Le paquet livre un index.php qui cherche l'application dans « ../tagtoa-app/ ». Sur le serveur, l'application
 * est dans « ../releases/<version>/tagtoa-app/ », celle que désigne le lien « ../current ». On lit ce lien avec
 * readlink() (un appel système direct) et non en traversant `current/…` : PHP garde en mémoire la résolution des
 * chemins (realpath cache, ~2 min) et continuerait à servir l'ancienne version après la bascule.
 */
$fichier = $argv[1] ?? null;
if (! $fichier || ! is_file($fichier)) {
    fwrite(STDERR, "usage : php relocate-index.php index.php\n");
    exit(2);
}
$s = file_get_contents($fichier);

if (str_contains($s, '$tagtoaApp')) {      // déjà réécrit (copie d'une copie) : rien à faire
    exit(0);
}
$s = str_replace("__DIR__.'/../tagtoa-app/", "\$tagtoaApp.'/", $s, $n);
if ($n < 3) {
    fwrite(STDERR, "index.php inattendu : $n référence(s) à ../tagtoa-app/ (3 attendues)\n");
    exit(1);
}
$s = preg_replace(
    "/^(define\('LARAVEL_START'.*)$/m",
    "\$1\n\n\$tagtoaApp = dirname(__DIR__).'/releases/'.basename((string) @readlink(__DIR__.'/../current')).'/tagtoa-app';",
    $s, 1, $d
);
if ($d !== 1) {
    fwrite(STDERR, "index.php inattendu : define('LARAVEL_START') introuvable\n");
    exit(1);
}
file_put_contents($fichier, $s);
