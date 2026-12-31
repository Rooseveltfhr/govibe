<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('notify:reminders')->dailyAt('08:00');
Schedule::command('birthday:wishes')->dailyAt('09:00');

// Facturation des abonnements. Tôt le matin : les factures partent avant que
// l'équipe et les clients ne commencent leur journée.
Schedule::command('abonnements:facturer')
    ->dailyAt('06:00')
    ->withoutOverlapping();

// Avant la tournée de 06:00 et les rappels de 08:00 : un paiement abouti ne se
// réclame pas.
Schedule::command('factures:relire-paiements')->everyTenMinutes()->withoutOverlapping(30);

// Hébergement : création des comptes payés, suspension et réouverture.
Schedule::command('hebergement:traiter')->everyMinute()->withoutOverlapping(30);

// Noms de domaine. « traiter » est le filet de la file d'attente : une commande
// payée est exécutée même si le worker est tombé.
Schedule::command('domaines:traiter')->everyFiveMinutes()->withoutOverlapping(30);
Schedule::command('domaines:suivre')->hourly()->withoutOverlapping(60);
Schedule::command('domaines:synchroniser')->dailyAt('04:20')->withoutOverlapping();
Schedule::command('domaines:rappels')->dailyAt('08:30')->withoutOverlapping();
