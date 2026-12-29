<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Connexion : 5 essais par minute pour un même couple e-mail + adresse IP.
        // Le compteur porte l'e-mail ET l'IP : limiter par IP seule laisserait un
        // attaquant derrière un réseau mobile partagé bloquer tout le monde ;
        // limiter par e-mail seul laisserait n'importe qui verrouiller un compte.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(
            strtolower((string) $request->input('email')).'|'.$request->ip()
        ));

        // Inscription et mot de passe oublié : par IP, plus serré.
        RateLimiter::for('auth-open', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
    }
}
