<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\AuthentifieClient;
use App\Http\Middleware\DomaineApplication;
use App\Http\Middleware\EntetesSecurite;
use App\Http\Middleware\ERPMiddleware;
use App\Support\Marque;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // L'aiguillage entre les deux domaines s'applique à TOUTES les pages,
        // pas seulement à l'ERP : la règle inverse — une page publique demandée
        // sur le domaine applicatif — ne peut se poser qu'ici. Posé en tête,
        // il tranche avant que la session ne soit ouverte.
        $middleware->web(prepend: [
            DomaineApplication::class,
        ]);

        $middleware->web(append: [
            EntetesSecurite::class,
        ]);

        // Un client déjà connecté qui rouvre la page de connexion va dans son
        // espace, pas à l'accueil.
        $middleware->redirectUsersTo(fn (Request $request) => $request->routeIs('portail.*', 'voadix.*.portail.*')
            ? Marque::courante()->lien('portail.tableau-bord')
            : '/');

        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'erp' => ERPMiddleware::class,
            'client' => AuthentifieClient::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Jamais recopiés dans la session après une erreur de formulaire.
        $exceptions->dontFlash(['mot_de_passe', 'code_transfert', 'cle']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
