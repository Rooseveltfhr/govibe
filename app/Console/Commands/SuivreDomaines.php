<?php

namespace App\Console\Commands;

use App\Models\CommandeDomaine;
use App\Services\Domaines\CommandesDomaine;
use App\Services\Domaines\ExecutionDomaine;
use App\Services\PaiementService;
use Illuminate\Console\Command;

class SuivreDomaines extends Command
{
    protected $signature = 'domaines:suivre';

    protected $description = 'Relit les transferts en cours et les paiements automatiques sans verdict';

    public function handle(ExecutionDomaine $execution, PaiementService $paiements, CommandesDomaine $commandes): int
    {
        CommandeDomaine::with('registraire')->where('statut', 'transfert_en_cours')
            ->chunkById(100, fn ($lot) => $lot->each(
                fn ($c) => $this->isoler(fn () => $execution->suivreTransfert($c))
            ));

        // Le client qui paie puis ferme son navigateur ne revient jamais sur
        // la page de retour : sans cette relecture, il aurait payé pour rien.
        $enAttente = fn () => CommandeDomaine::with('paiement')
            ->where('statut', 'paiement_attente')->where('mode_paiement', 'api');

        $enAttente()->where('created_at', '<', now()->subMinutes(5))
            ->whereHas('paiement', fn ($q) => $q->where('statut', 'en_attente'))
            ->chunkById(100, fn ($lot) => $lot->each(
                fn ($c) => $this->isoler(fn () => $paiements->verifier($c->paiement))
            ));

        // Un montant discordant attend un agent : il ne s'annule pas seul.
        $enAttente()->where('created_at', '<', now()->subHours(config('domaines.expiration_impayee_heures')))
            ->whereHas('paiement', fn ($q) => $q->where('statut', '!=', 'verification'))
            ->chunkById(100, fn ($lot) => $lot->each(
                fn ($c) => $this->isoler(fn () => $commandes->annuler($c, 'Jamais réglée.'))
            ));

        return self::SUCCESS;
    }

    /** Une commande qui échoue ne doit pas arrêter la tournée. */
    private function isoler(callable $action): void
    {
        try {
            $action();
        } catch (\Throwable $e) {
            report($e);
            $this->error($e->getMessage());
        }
    }
}
