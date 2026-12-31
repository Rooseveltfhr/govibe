<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Paiement;
use App\Services\Factures\ReglementFacture;
use Illuminate\Console\Command;

/** Le client a payé puis fermé son navigateur : personne d'autre ne le dira. */
class RelirePaiementsFactures extends Command
{
    protected $signature = 'factures:relire-paiements';

    protected $description = 'Demande aux passerelles le sort des paiements de facture commencés';

    public function handle(ReglementFacture $reglements): int
    {
        $enPanne = [];

        Paiement::where('payable_type', (new Invoice)->getMorphClass())
            ->where('mode', 'api')->where('statut', 'en_attente')
            // Laisse au client le temps de finir.
            ->where('created_at', '<', now()->subMinutes(5))
            ->eachById(function (Paiement $p) use ($reglements, &$enPanne) {
                if (! isset($enPanne[$p->passerelle_id]) && ! $reglements->relire($p)) {
                    $enPanne[$p->passerelle_id] = true;
                }
            }, 100);

        return self::SUCCESS;
    }
}
