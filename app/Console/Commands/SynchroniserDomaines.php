<?php

namespace App\Console\Commands;

use App\Domaines\Registraires\RegistraireException;
use App\Models\Domaine;
use App\Models\EvenementDomaine;
use App\Models\Registraire;
use App\Services\Domaines\AlerteDomaine;
use App\Services\Domaines\CoutsDomaine;
use Illuminate\Console\Command;

class SynchroniserDomaines extends Command
{
    protected $signature = 'domaines:synchroniser {--limite=1000 : Domaines relus au maximum}';

    protected $description = 'Relit les coûts, le solde et l\'état des domaines chez le registraire';

    public function handle(CoutsDomaine $couts, AlerteDomaine $alertes): int
    {
        foreach (Registraire::where('actif', true)->get() as $registraire) {
            if (! $registraire->estConfigure()) {
                continue;
            }

            try {
                $couts->actualiser($registraire);

                if ($registraire->soldeBas()) {
                    $alertes->soldeBas($registraire);
                }

                $this->relire($registraire);
            } catch (RegistraireException $e) {
                // Clé refusée, quota ou panne : inutile d'insister domaine par
                // domaine, la prochaine tournée reprendra où elle s'est arrêtée.
                report($e);
                $this->error("{$registraire->nom} : {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function relire(Registraire $registraire): void
    {
        $api = $registraire->api();

        // Les plus anciennement relus d'abord : au-delà de la limite, tous
        // finissent par passer.
        $domaines = Domaine::geres()->where('registraire_id', $registraire->id)
            ->where('environnement', $registraire->environnement)
            ->orderBy('synchronise_le')->limit((int) $this->option('limite'))->get();

        foreach ($domaines as $domaine) {
            $info = $api->trouver($domaine->nom);

            if ($info) {
                $domaine->appliquer($info);

                continue;
            }

            $domaine->update(['statut' => 'sorti', 'synchronise_le' => now()]);
            EvenementDomaine::noter('sorti', 'systeme', $domaine);
        }

        $this->info("{$registraire->nom} : {$domaines->count()} domaine(s) relus.");
    }
}
