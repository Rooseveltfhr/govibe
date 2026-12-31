<?php

namespace App\Providers;

use App\Http\Middleware\AuthentifieClient;
use App\Models\ComptePortail;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Toute connexion d'un client note le mot de passe qui l'a ouverte,
        // y compris celle que rétablit le cookie « rester connecté » sur une
        // page que le garde de l'espace client ne protège pas.
        Event::listen(function (Login $connexion) {
            if ($connexion->guard === 'client' && $connexion->user instanceof ComptePortail) {
                session()->put(AuthentifieClient::EMPREINTE, AuthentifieClient::empreinte($connexion->user));
            }
        });
    }
}
