<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| TAGTOA — routes de l'application hôte
|--------------------------------------------------------------------------
| Tout le produit (accueil `/`, back-office `/tagtoa/*`, pages publiques
| `/pay`, `/menu`, `/links`…) vient du module Modules/Tagtoa. Ici : seulement
| ce que l'ancien hôte (Biztap) fournissait — connexion, inscription, mot de
| passe oublié, pages légales. Les noms de route (`login`, `register`,
| `password.request`, `terms.conditions`, `privacy.policy`) sont ceux que les
| vues du module appellent : ne pas les renommer.
*/

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login');

    Route::get('/register', [RegisterController::class, 'show'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:auth-open');

    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:auth-open')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:auth-open')->name('password.update');
});

Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::view('/terms-and-conditions', 'pages.legal', ['titre' => 'Conditions d\'utilisation'])->name('terms.conditions');
Route::view('/privacy-policy', 'pages.legal', ['titre' => 'Politique de confidentialité'])->name('privacy.policy');
