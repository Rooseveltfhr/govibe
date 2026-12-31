<?php

/*
| Le site VOADIX, sur son propre domaine. Chargé AVANT les routes GOVIBE : à
| adresse égale (« / », par exemple), la première déclarée répond.
*/

use App\Http\Controllers\CommandeAbonnementController;
use App\Http\Controllers\DomaineController;
use App\Http\Controllers\HebergementController;
use App\Http\Controllers\VoadixController;
use App\Http\Middleware\ActiverVoadix;
use Illuminate\Support\Facades\Route;

$domaine = config('voadix.domaine');

if (! $domaine) {
    return;
}

Route::domain('www.'.$domaine)->any('/{chemin?}', [VoadixController::class, 'sansWww'])->where('chemin', '.*');

Route::domain($domaine)->group(function () {
    Route::get('/sitemap.xml', [VoadixController::class, 'plan'])->name('voadix.sitemap');

    foreach (array_keys(config('voadix.langues')) as $langue) {
        Route::prefix($langue === array_key_first(config('voadix.langues')) ? '' : $langue)
            ->name("voadix.{$langue}.")
            ->middleware(ActiverVoadix::class.':'.$langue)
            ->group(function () {
                Route::get('/', [VoadixController::class, 'accueil'])->name('home');

                Route::get('/domains', [DomaineController::class, 'recherche'])
                    ->middleware('throttle:20,1,domaines-recherche')->name('domaines.recherche');
                Route::get('/domains/transfer', [DomaineController::class, 'transfert'])->name('domaines.transfert');
                Route::get('/domains/order', [DomaineController::class, 'commande'])->name('domaines.commande');
                Route::post('/domains/order', [DomaineController::class, 'store'])
                    ->middleware('throttle:10,10,domaines-commande')->name('domaines.store');
                Route::get('/domains/thanks', [DomaineController::class, 'merci'])->name('domaines.merci');

                Route::get('/order/thanks', [CommandeAbonnementController::class, 'merci'])->name('abonnements.merci');
                Route::get('/order/{plan}', [CommandeAbonnementController::class, 'commande'])->name('abonnements.commande');
                Route::post('/order/{plan}', [CommandeAbonnementController::class, 'store'])
                    ->middleware('throttle:10,10,abonnements-commande')->name('abonnements.store');

                Route::get('/hosting-access/{jeton}', [HebergementController::class, 'acces'])
                    ->middleware('throttle:20,1,hebergement-acces')->where('jeton', '[A-Za-z0-9]{48}')->name('hebergement.acces');

                Route::prefix('account')->name('portail.')->group(fn () => (require __DIR__.'/portail.php')([
                    'connexion' => 'login', 'inscription' => 'register', 'deconnexion' => 'logout',
                    'verification' => 'verify', 'oubli' => 'forgot-password', 'nouveau' => 'reset-password',
                    'services' => 'services', 'factures' => 'invoices', 'domaines' => 'domains',
                    'renouveler' => 'renew', 'serveurs' => 'nameservers', 'depart' => 'transfer-out', 'verrouiller' => 'lock',
                ]));

                Route::get('/{service}', [VoadixController::class, 'service'])
                    ->whereIn('service', collect(config('voadix.familles'))->collapse()->except('domains')->keys()->all())
                    ->name('service');
            });
    }

    // Tout le reste appartient à GOVIBE et ne doit pas répondre ici : le même
    // contenu à deux adresses, ou l'ERP sur un domaine de plus. Les retours de
    // paiement et la sonde passent, eux, sur tous les hôtes.
    Route::any('/{chemin}', [VoadixController::class, 'inconnu'])
        ->where('chemin', '(?!up$|paiement/(?:retour|notification)/).+');
});
