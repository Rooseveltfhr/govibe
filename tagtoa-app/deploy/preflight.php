<?php

/**
 * TAGTOA — « pré-vol » : démarre la NOUVELLE release dans ce processus et lui fait servir de vraies requêtes
 * (mêmes middlewares, mêmes routes, même base que sur le web), AVANT qu'elle ne devienne la version active.
 *
 * Usage : php deploy/preflight.php     (depuis tagtoa-app/, avec le .env de production/sandbox)
 * Sortie : 0 = la release sert /up (200) et /login (< 500) ; 1 = elle ne démarre pas.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$attendus = ['/up' => static fn (int $c) => $c === 200, '/login' => static fn (int $c) => $c < 500];
foreach ($attendus as $chemin => $accepte) {
    try {
        $code = $kernel->handle(Illuminate\Http\Request::create($chemin, 'GET'))->getStatusCode();
    } catch (Throwable $e) {
        fwrite(STDERR, "pré-vol : $chemin a levé ".$e::class.' : '.$e->getMessage()."\n");
        exit(1);
    }
    if (! $accepte($code)) {
        fwrite(STDERR, "pré-vol : $chemin a répondu $code\n");
        exit(1);
    }
}
echo "pré-vol OK\n";
