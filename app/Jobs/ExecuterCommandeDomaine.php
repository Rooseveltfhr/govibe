<?php

namespace App\Jobs;

use App\Services\Domaines\ExecutionDomaine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Une seule tentative au niveau de la file : c'est la commande qui porte ses
 * propres reprises, car elle seule sait si l'achat a déjà été envoyé. La tâche
 * planifiée `domaines:traiter` relance ce qui doit l'être.
 */
class ExecuterCommandeDomaine implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $commandeId) {}

    public function handle(ExecutionDomaine $execution): void
    {
        $execution->executer($this->commandeId);
    }
}
