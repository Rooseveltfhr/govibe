<?php

namespace App\Console\Commands;

use App\Services\Hebergement\ComptesHebergement;
use Illuminate\Console\Command;

class TraiterHebergement extends Command
{
    protected $signature = 'hebergement:traiter';

    protected $description = 'Crée les comptes d\'hébergement payés, suspend et rouvre selon les abonnements';

    public function handle(ComptesHebergement $comptes): int
    {
        $this->info('Comptes traités : '.$comptes->traiter());

        return self::SUCCESS;
    }
}
