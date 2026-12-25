<?php

namespace App\Console\Commands;

use App\Models\CommandeDomaine;
use App\Services\Domaines\ExecutionDomaine;
use Illuminate\Console\Command;

/** Filet de sécurité de la file : reprend ce qu'un worker n'a pas terminé. */
class TraiterDomaines extends Command
{
    protected $signature = 'domaines:traiter';

    protected $description = 'Exécute les commandes de domaine réglées qui attendent chez nous';

    public function handle(ExecutionDomaine $execution): int
    {
        // Worker tué en plein appel. L'exécution relira l'état chez le
        // registraire avant tout nouvel achat : la remettre en file est sûr.
        CommandeDomaine::where('statut', 'en_cours')
            ->where('en_cours_depuis', '<', now()->subMinutes(15))
            ->update(['statut' => 'payee', 'en_cours_depuis' => null]);

        $ids = CommandeDomaine::where('statut', 'payee')
            ->where(fn ($q) => $q->whereNull('prochaine_tentative_le')->orWhere('prochaine_tentative_le', '<=', now()))
            ->oldest('id')->limit(50)->pluck('id');

        foreach ($ids as $id) {
            $execution->executer($id);
        }

        $this->info("Commandes traitées : {$ids->count()}");

        return self::SUCCESS;
    }
}
