<?php

use App\Http\Middleware\MultiTenant;
use App\Http\Middleware\SandboxGate;
use App\Http\Middleware\ValidUser;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Derrière le serveur web de l'hébergeur (Apache/nginx de DirectAdmin) :
        // l'adresse IP et le schéma https viennent des en-têtes X-Forwarded-*.
        // Configurable : TRUSTED_PROXIES=* n'est PAS le défaut.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') ? explode(',', env('TRUSTED_PROXIES')) : null);

        // Sandbox (APP_ENV=staging) : mot de passe + noindex. Sans effet ailleurs. En tête de pile : rien ne passe avant.
        $middleware->prepend(SandboxGate::class);

        // Les noms que les routes du module utilisent (hérités de l'ancien hôte).
        $middleware->alias([
            'valid.user'         => ValidUser::class,
            'multi_tenant'       => MultiTenant::class,
            'role'               => RoleMiddleware::class,
            'permission'         => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);

        // Un visiteur non connecté qui ouvre le back-office va se connecter.
        $middleware->redirectGuestsTo(fn (Request $request) => route('login', ['redirect' => $request->fullUrl()]));
        $middleware->redirectUsersTo('/tagtoa/home');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

// Hébergement DirectAdmin : l'application vit HORS de `public_html` (jamais de .env
// ni de code lisible depuis le web). Le paquet de déploiement dépose à côté un
// fichier `.public-path` qui dit où est le dossier public ; sans lui (poste de
// développement, tests), Laravel garde son dossier `public/` habituel.

if (is_file($fichier = dirname(__DIR__).'/.public-path')) {
    $app->usePublicPath(realpath(dirname(__DIR__).'/'.trim((string) file_get_contents($fichier))) ?: dirname(__DIR__).'/public');
}

return $app;
