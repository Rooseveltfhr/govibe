<?php

namespace App\Console\Commands;

use App\Models\Domaine;
use App\Models\EvenementDomaine;
use App\Services\Domaines\AlerteDomaine;
use Illuminate\Console\Command;

class RappelerDomaines extends Command
{
    protected $signature = 'domaines:rappels';

    protected $description = 'Prévient les clients dont le domaine arrive à échéance';

    public function handle(AlerteDomaine $alertes): int
    {
        $seuils = collect(config('domaines.rappels_jours'))->sort()->values();
        $envoyes = 0;

        Domaine::geres()->with('client')
            ->where('environnement', 'production')
            ->where('expire_le', '>', now())
            ->where('expire_le', '<=', now()->addDays($seuils->max() + 1))
            ->chunkById(200, function ($lot) use ($seuils, $alertes, &$envoyes) {
                foreach ($lot as $domaine) {
                    $jours = $domaine->joursRestants();
                    // Le palier le plus proche : si la tâche n'a pas tourné
                    // pendant une semaine, un seul message part, le bon.
                    $seuil = $seuils->first(fn ($s) => $jours <= $s);

                    if ($seuil === null || ($domaine->dernier_rappel !== null && $domaine->dernier_rappel <= $seuil)) {
                        continue;
                    }

                    // Un renouvellement déjà réglé n'a pas à être réclamé.
                    if ($domaine->commandes()->reservantes()->exists()) {
                        continue;
                    }

                    // Noté avant l'envoi : mieux vaut un rappel perdu, le
                    // suivant viendra, qu'un client relancé en boucle.
                    $domaine->update(['dernier_rappel' => $seuil]);
                    $alertes->rappel($domaine, max(1, $jours));
                    EvenementDomaine::noter('rappel', 'systeme', $domaine, donnees: ['jours' => $jours]);
                    $envoyes++;
                }
            });

        $this->info("Rappels envoyés : {$envoyes}");

        return self::SUCCESS;
    }
}
