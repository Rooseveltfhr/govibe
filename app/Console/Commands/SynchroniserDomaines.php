<?php

namespace App\Console\Commands;

use App\Domaines\Registraires\RegistraireException;
use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\EvenementDomaine;
use App\Models\Registraire;
use App\Services\Domaines\AlerteDomaine;
use App\Services\Domaines\CoutsDomaine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SynchroniserDomaines extends Command
{
    protected $signature = 'domaines:synchroniser {--limite=1000 : Domaines relus au maximum}';

    protected $description = 'Relit les coûts, le solde et l\'état des domaines chez le registraire';

    public function handle(CoutsDomaine $couts, AlerteDomaine $alertes): int
    {
        foreach (Registraire::where('actif', true)->get() as $registraire) {
            if ($registraire->estManuel() || ! $registraire->estConfigure()) {
                continue;
            }

            try {
                $couts->actualiser($registraire);

                if ($registraire->soldeBas()) {
                    $alertes->soldeBas($registraire);
                }

                $this->relire($registraire, $alertes);
            } catch (RegistraireException $e) {
                // La prochaine tournée reprendra où celle-ci s'est arrêtée.
                report($e);
                $this->error("{$registraire->nom} : {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function relire(Registraire $registraire, AlerteDomaine $alertes): void
    {
        $api = $registraire->api();
        $absents = [];
        $lus = 0;
        $echecsDeSuite = 0;

        // Les plus anciennement relus d'abord : au-delà de la limite, tous
        // finissent par passer. Un domaine sorti depuis peu est relu aussi, pour
        // revenir de lui-même si sa disparition n'était qu'un incident.
        $domaines = Domaine::where('registraire_id', $registraire->id)
            ->where('environnement', $registraire->environnement)
            ->where(fn ($q) => $q->where('statut', 'actif')->orWhere('updated_at', '>', now()->subDays(60)))
            ->orderBy('synchronise_le')->limit((int) $this->option('limite'))->get();

        foreach ($domaines as $domaine) {
            try {
                $info = $api->trouver($domaine->nom);
                $echecsDeSuite = 0;
            } catch (RegistraireException $e) {
                // Clé refusée, débit limité ou panne générale : on arrête tout.
                // Sinon ce domaine passe son tour, sans bloquer les suivants.
                if (in_array($e->codeHttp, [401, 429], true) || ++$echecsDeSuite >= 5) {
                    throw $e;
                }

                report($e);
                DB::table('domaines')->where('id', $domaine->id)->update(['synchronise_le' => now()]);

                continue;
            }

            $lus++;

            if ($info && $domaine->statut === 'sorti' && $this->racheteParUnAutre($domaine)) {
                continue;
            }

            if ($info) {
                if ($domaine->statut === 'sorti') {
                    $domaine->statut = 'actif';
                    EvenementDomaine::noter('revenu', 'systeme', $domaine);
                }

                $domaine->appliquer($info);
            } elseif ($domaine->statut === 'actif') {
                $absents[] = $domaine;
            } else {
                // Sans toucher updated_at, qui mesure depuis quand il est sorti.
                DB::table('domaines')->where('id', $domaine->id)->update(['synchronise_le' => now()]);
            }
        }

        $this->constaterAbsences($registraire, $absents, $lus, $alertes);
        $this->info("{$registraire->nom} : {$lus} domaine(s) relus.");
    }

    /** Le nom est revenu parce qu'une commande en cours l'achète : il ira à elle. */
    private function racheteParUnAutre(Domaine $domaine): bool
    {
        return CommandeDomaine::engagees()->where('nom', $domaine->nom)
            ->where('type', '!=', 'renouvellement')->exists();
    }

    /** @param array<int, Domaine> $absents */
    private function constaterAbsences(Registraire $registraire, array $absents, int $lus, AlerteDomaine $alertes): void
    {
        // Beaucoup d'absents d'un coup : c'est la clé d'un autre compte, pas
        // des clients qui partent. Rien n'est retiré.
        $tous = $lus > 1 && count($absents) === $lus;

        if ($tous || (count($absents) > 3 && count($absents) > $lus * 0.2)) {
            $alertes->absencesMassives($registraire, count($absents), $lus);

            return;
        }

        foreach ($absents as $domaine) {
            $domaine->absences++;
            $domaine->synchronise_le = now();

            if ($domaine->absences >= 3) {
                $domaine->statut = 'sorti';
                EvenementDomaine::noter('sorti', 'systeme', $domaine);
                $alertes->domaineSorti($domaine);
            }

            $domaine->save();
        }
    }
}
