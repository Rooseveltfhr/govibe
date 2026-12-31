<?php

namespace App\Services\Domaines;

use App\Models\Registraire;

class CoutsDomaine
{
    /** Relit le solde et les coûts d'achat de toutes les extensions du registraire. */
    public function actualiser(Registraire $registraire): void
    {
        // Registre sans API : ses coûts sont saisis par l'équipe.
        if ($registraire->estManuel()) {
            return;
        }

        $api = $registraire->api();
        $registraire->update(['solde' => $api->solde(), 'solde_verifie_le' => now()]);

        $tarifs = $registraire->tarifs()->get();

        if ($tarifs->isEmpty()) {
            return;
        }

        $couts = $api->couts($tarifs->pluck('extension')->all());

        foreach ($tarifs as $tarif) {
            // Extension absente de la réponse : le coût redevient inconnu, donc
            // la vente se ferme, plutôt que de rester sur un ancien prix.
            $c = $couts[$tarif->extension] ?? null;

            $tarif->update([
                'cout_enregistrement' => $c['enregistrement'] ?? null,
                'cout_renouvellement' => $c['renouvellement'] ?? null,
                'cout_transfert' => $c['transfert'] ?? null,
                'couts_verifies_le' => now(),
            ]);
        }
    }
}
