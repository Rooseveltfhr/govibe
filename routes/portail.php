<?php

/*
| Les pages de l'espace client, déclarées une fois pour chaque site : GOVIBE
| sous /portail, VOADIX sous /account dans chacune de ses langues. Seules les
| adresses changent ; noms, contrôleurs et limites restent les mêmes.
*/

use App\Http\Controllers\HebergementController;
use App\Http\Controllers\Portail\AuthController;
use App\Http\Controllers\Portail\DomaineController;
use App\Http\Controllers\Portail\FactureController;
use App\Http\Controllers\Portail\MotDePasseController;
use App\Http\Controllers\Portail\TableauBordController;
use Illuminate\Support\Facades\Route;

return function (array $c): void {
    // Chaque action a son propre compteur : dix connexions ratées ne doivent
    // pas empêcher de demander un nouveau mot de passe.
    Route::middleware('guest:client')->group(function () use ($c) {
        Route::get($c['connexion'], [AuthController::class, 'formulaireConnexion'])->name('connexion');
        Route::post($c['connexion'], [AuthController::class, 'connexion'])
            ->middleware('throttle:10,1,portail-connexion')->name('connexion.post');
        Route::get($c['inscription'], [AuthController::class, 'formulaireInscription'])->name('inscription');
        Route::post($c['inscription'], [AuthController::class, 'inscription'])
            ->middleware('throttle:5,10,portail-inscription')->name('inscription.post');

        Route::get($c['oubli'], [MotDePasseController::class, 'demande'])->name('oubli');
        Route::post($c['oubli'], [MotDePasseController::class, 'envoyer'])
            ->middleware('throttle:5,10,portail-oubli')->name('oubli.post');
    });

    // Hors du groupe « invité » : le lien reçu doit marcher aussi sur l'appareil
    // où l'on est resté connecté, seul moyen de remplacer un mot de passe volé.
    Route::get($c['nouveau'].'/{jeton}', [MotDePasseController::class, 'formulaire'])->name('nouveau');
    Route::post($c['nouveau'], [MotDePasseController::class, 'changer'])
        ->middleware('throttle:10,10,portail-nouveau')->name('nouveau.post');

    Route::get($c['verification'].'/{jeton}', [AuthController::class, 'verifier'])
        ->middleware('throttle:10,10,portail-verification')->name('verification');
    Route::get($c['verification'], [AuthController::class, 'attenteVerification'])->name('verification.attente');
    Route::post($c['verification'], [AuthController::class, 'renvoyerVerification'])
        ->middleware('throttle:3,10,portail-renvoi')->name('verification.renvoyer');
    Route::post($c['deconnexion'], [AuthController::class, 'deconnexion'])->name('deconnexion');

    // Espace authentifié : compte actif et adresse vérifiée.
    Route::middleware('client')->group(function () use ($c) {
        Route::get('/', [TableauBordController::class, 'index'])->name('tableau-bord');
        Route::get($c['services'], [TableauBordController::class, 'services'])->name('services');
        Route::get($c['services'].'/{compte}', [HebergementController::class, 'depuisEspace'])->name('services.hebergement');
        Route::get($c['factures'], [TableauBordController::class, 'factures'])->name('factures');
        Route::prefix($c['factures'].'/{reference}')->where(['reference' => '[A-Za-z0-9\-]+'])->name('factures.')->group(function () {
            Route::get('/', [FactureController::class, 'show'])->middleware('throttle:60,1,portail-facture')->name('show');
            Route::get('/pdf', [FactureController::class, 'pdf'])->middleware('throttle:20,1,portail-pdf')->name('pdf');
            Route::post('/', [FactureController::class, 'payer'])->middleware('throttle:10,10,portail-payer')->name('payer');
        });

        Route::prefix($c['domaines'])->name('domaines.')->group(function () use ($c) {
            Route::get('/', [DomaineController::class, 'index'])->name('index');
            Route::get('/{domaine}', [DomaineController::class, 'show'])->name('show');
            Route::get('/{domaine}/'.$c['renouveler'], [DomaineController::class, 'formulaireRenouvellement'])->name('renouveler');

            Route::middleware('throttle:30,1,portail-domaines')->group(function () use ($c) {
                Route::post('/{domaine}/'.$c['renouveler'], [DomaineController::class, 'renouveler'])->name('renouveler.post');
                Route::post('/{domaine}/dns', [DomaineController::class, 'ajouterDns'])->name('dns.ajouter');
                Route::delete('/{domaine}/dns/{id}', [DomaineController::class, 'supprimerDns'])
                    ->whereNumber('id')->name('dns.supprimer');
                Route::post('/{domaine}/'.$c['serveurs'], [DomaineController::class, 'serveurs'])->name('serveurs');
                Route::post('/{domaine}/'.$c['depart'], [DomaineController::class, 'partir'])->name('partir');
                Route::post('/{domaine}/'.$c['verrouiller'], [DomaineController::class, 'verrouiller'])->name('verrouiller');
            });
        });
    });
};
