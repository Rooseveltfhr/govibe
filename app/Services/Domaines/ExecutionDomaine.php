<?php

namespace App\Services\Domaines;

use App\Domaines\Registraires\InfoDomaine;
use App\Domaines\Registraires\RegistraireException;
use App\Domaines\Registraires\RegistrairePilote;
use App\Domaines\Registraires\ResultatAchat;
use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\EvenementDomaine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Exécute chez le registraire une commande déjà réglée.
 *
 * Règle tenue partout ici : `appel_lance_le` est écrit AVANT l'achat. Tant
 * qu'il est posé, l'achat a peut-être eu lieu ; on relit alors l'état réel chez
 * le registraire, et on ne renvoie jamais un achat qui n'est pas idempotent.
 */
class ExecutionDomaine
{
    public function __construct(
        private CommandesDomaine $commandes,
        private RechercheDomaine $recherche,
        private AlerteDomaine $alertes,
    ) {}

    public function executer(int $commandeId): void
    {
        $nom = CommandeDomaine::whereKey($commandeId)->value('nom');

        // Deux commandes sur le même nom ne s'exécutent jamais en parallèle.
        $verrou = $nom ? Cache::lock('domaine:'.$nom, 300) : null;

        if (! $verrou?->get()) {
            return;
        }

        try {
            // Mise à jour conditionnelle : un seul processus emporte la commande.
            $prise = CommandeDomaine::whereKey($commandeId)->where('statut', 'payee')->update([
                'statut' => 'en_cours',
                'en_cours_depuis' => now(),
                'tentatives' => DB::raw('tentatives + 1'),
            ]);

            if ($prise === 1) {
                $this->traiter(CommandeDomaine::with('registraire')->find($commandeId));
            }
        } finally {
            $verrou->release();
        }
    }

    private function traiter(CommandeDomaine $commande): void
    {
        try {
            if ($commande->registraire->environnement !== $commande->environnement) {
                throw new \DomainException('Le registraire a changé de mode (test/production) depuis cette commande.');
            }

            if ($commande->registraire->estManuel()) {
                $this->commandes->bloquer($commande,
                    "À faire à la main chez {$commande->registraire->nom}, puis à livrer avec l'échéance obtenue.");

                return;
            }

            $this->refuserSiAutreCommandeLancee($commande);
            $api = $commande->registraire->api();

            match ($commande->type) {
                'enregistrement' => $this->enregistrer($commande, $api),
                'renouvellement' => $this->renouveler($commande, $api),
                'transfert' => $this->transferer($commande, $api),
            };
        } catch (RegistraireException $e) {
            $this->surEchec($commande, $e);
        } catch (\DomainException $e) {
            $this->commandes->bloquer($commande, $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            $this->commandes->bloquer($commande, 'Erreur interne pendant l\'exécution. Consultez le journal.');
        }
    }

    private function enregistrer(CommandeDomaine $commande, RegistrairePilote $api): void
    {
        if ($commande->appel_lance_le) {
            // Une tentative précédente est restée sans réponse : le domaine
            // est peut-être déjà chez nous.
            if ($info = $api->trouver($commande->nom)) {
                $this->livrerDomaine($commande, $api, $info, new ResultatAchat(null, null, $info));

                return;
            }
        } else {
            $etat = $api->disponibilites([$commande->nom])[$commande->nom] ?? null;

            if (! $etat?->disponible || Domaine::occupant($commande->environnement)->where('nom', $commande->nom)->exists()) {
                throw new \DomainException('Le domaine n\'est plus disponible. Proposez un autre nom ou remboursez.');
            }

            $couts = $api->coutsPour($commande->nom, $commande->annees);
            $this->refuserSiPerte($commande, $etat->premium || $couts['premium'], $couts['enregistrement']);
        }

        $achat = $this->acheter($commande, fn () => $api->enregistrer(
            $commande->nom, $commande->annees, $commande->titulaire ?? [], $commande->cle_idempotence,
        ));
        $info = $achat->domaine
            ?? $api->trouver($commande->nom)
            ?? throw new RegistraireException('Achat accepté mais domaine introuvable.', RegistraireException::INCERTAIN);

        $this->livrerDomaine($commande, $api, $info, $achat);
    }

    private function renouveler(CommandeDomaine $commande, RegistrairePilote $api): void
    {
        $domaine = $commande->domaine ?? throw new \DomainException('Domaine introuvable.');
        $info = $api->trouver($commande->nom)
            ?? throw new \DomainException('Le domaine n\'est plus dans le compte du registraire.');

        if ($commande->appel_lance_le) {
            if (! $info->expireLe?->gt($commande->expiration_avant)) {
                throw new RegistraireException(
                    'Renouvellement demandé, mais l\'échéance n\'a pas avancé. À contrôler chez le registraire.',
                    RegistraireException::INCERTAIN,
                );
            }

            $this->livrerRenouvellement($commande, $domaine, $info, new ResultatAchat(null, null, $info));

            return;
        }

        if (! $info->expireLe) {
            throw new \DomainException('Le registraire ne donne pas l\'échéance : renouvellement impossible à contrôler.');
        }

        // L'échéance notée à la commande a déjà avancé : un agent a renouvelé à
        // la main. Recommencer achèterait une année que personne n'a payée.
        if ($commande->expiration_avant && $info->expireLe->gt($commande->expiration_avant->copy()->addDays(300))) {
            throw new \DomainException('Ce domaine est déjà renouvelé chez le registraire. Utilisez « Vérifier et livrer ».');
        }

        $commande->update(['expiration_avant' => $info->expireLe]);

        // À perte ou non, un domaine en service se renouvelle : le perdre
        // coûterait bien plus au client que l'écart. L'équipe est prévenue.
        $couts = $api->coutsPour($commande->nom, $commande->annees);

        if ($couts['premium']) {
            throw new \DomainException('Renouvellement premium : le prix se traite à la main.');
        }

        if ($couts['renouvellement'] !== null && $couts['renouvellement'] > (float) $commande->prix_ht) {
            EvenementDomaine::noter('renouvele_a_perte', 'systeme', $domaine, $commande, ['cout' => $couts['renouvellement']]);
        }

        $achat = $this->acheter($commande, fn () => $api->renouveler($commande->nom, $commande->annees));

        $this->livrerRenouvellement($commande, $domaine, $achat->domaine ?? $api->trouver($commande->nom), $achat);
    }

    private function transferer(CommandeDomaine $commande, RegistrairePilote $api): void
    {
        $etat = $api->etatTransfert($commande->nom);

        // Le registraire ne connaît que le nom, pas l'acheteur : seul un transfert
        // envoyé par CETTE commande lui appartient. Adopter celui d'un autre
        // donnerait son domaine sans que le code soit jamais vérifié.
        if ($commande->appel_lance_le && in_array($etat, ['en_cours', 'termine'], true)) {
            $this->transfertLance($commande, new ResultatAchat(null, null));

            return;
        }

        if ($commande->appel_lance_le) {
            throw $etat === null
                ? new RegistraireException('Transfert demandé, mais le registraire n\'en a pas trace. À contrôler.', RegistraireException::INCERTAIN)
                : new \DomainException('Le registraire a refusé ou suspendu ce transfert. Corrigez le code, puis confirmez que rien n\'a été débité pour le renvoyer.');
        }

        if ($etat === 'en_cours') {
            throw new \DomainException('Un transfert que cette commande n\'a pas lancé est déjà en cours pour ce domaine.');
        }

        if (Domaine::occupant($commande->environnement)->where('nom', $commande->nom)->exists()) {
            throw new \DomainException('Ce domaine est déjà géré pour un client.');
        }

        $couts = $api->coutsPour($commande->nom, 1);
        $this->refuserSiPerte($commande, $couts['premium'], $couts['transfert']);

        $this->transfertLance($commande, $this->acheter($commande, fn () => $api->transferer(
            $commande->nom, (string) $commande->code_transfert, $commande->titulaire ?? [],
        )));
    }

    /**
     * Envoie l'achat, marque posée avant l'appel.
     *
     * La marque n'est retirée que si CET appel est refusé sans rien acheter. Un
     * refus pendant une simple lecture (clé révoquée, débit limité) ne dit rien
     * de l'achat précédent : l'effacer alors ferait payer deux fois.
     *
     * @param  callable(): ResultatAchat  $appel
     */
    private function acheter(CommandeDomaine $commande, callable $appel): ResultatAchat
    {
        $dejaTente = $commande->appel_lance_le !== null;

        if (! $dejaTente) {
            $commande->update(['appel_lance_le' => now()]);
        }

        try {
            return $appel();
        } catch (RegistraireException $e) {
            if (! $dejaTente && $e->nature !== RegistraireException::INCERTAIN) {
                $commande->update([
                    'appel_lance_le' => null,
                    // L'ancienne clé rejouerait la même réponse négative.
                    'cle_idempotence' => (string) Str::uuid(),
                ]);
            }

            throw $e;
        }
    }

    /**
     * Un agent a fait l'achat à la main chez le registraire (nom premium,
     * reprise d'incident) : la commande est livrée sur ce que le registraire
     * montre réellement, jamais sur parole. Un registre sans API ne montre
     * rien : l'agent recopie alors l'échéance qu'il y a obtenue.
     */
    public function rattacher(
        CommandeDomaine $commande,
        int $userId,
        ?Carbon $expireLe = null,
        ?float $cout = null,
    ): void {
        $verrou = Cache::lock('domaine:'.$commande->nom, 60);

        if (! $verrou->get()) {
            throw new \DomainException('Cette commande est en cours d\'exécution. Réessayez dans un instant.');
        }

        try {
            $commande->refresh();

            if (! in_array($commande->statut, ['a_verifier', 'transfert_en_cours'], true) || ! $commande->invoice_id) {
                throw new \DomainException('Seule une commande réglée et à vérifier peut être livrée à la main.');
            }

            if ($commande->registraire->environnement !== $commande->environnement) {
                throw new \DomainException('Le registraire n\'est plus dans le mode de cette commande.');
            }

            $this->refuserSiAutreCommandeLancee($commande);
            $api = $commande->registraire->api();

            if ($manuel = $commande->registraire->estManuel()) {
                if (! $expireLe?->isFuture()) {
                    throw new \DomainException('Indiquez l\'échéance donnée par le registre.');
                }

                // Douze mois sont vendus : au-delà, c'est une faute de frappe,
                // et aucun registre ne viendrait la corriger ensuite.
                $base = $commande->type === 'renouvellement' ? ($commande->domaine?->expire_le ?? now()) : now();

                if ($commande->type !== 'transfert' && $expireLe->gt($base->copy()->addMonths(14))) {
                    throw new \DomainException('Cette échéance dépasse les douze mois vendus. Vérifiez l\'année.');
                }

                $info = new InfoDomaine($commande->nom, $expireLe, $commande->domaine?->serveurs ?? [], false);
            } else {
                try {
                    $info = $api->trouver($commande->nom);
                } catch (RegistraireException $e) {
                    throw new \DomainException($e->getMessage());
                }
            }

            if (! $info) {
                throw new \DomainException("{$commande->nom} n'est pas dans le compte {$commande->registraire->nom}.");
            }

            $achat = new ResultatAchat(null, $manuel ? $cout : null, $info);

            if ($commande->type !== 'renouvellement') {
                $this->livrerDomaine($commande, $api, $info, $achat);
            } else {
                $domaine = $commande->domaine ?? throw new \DomainException('Domaine introuvable.');
                $avant = $commande->expiration_avant ?? $domaine->expire_le;

                if (! $info->expireLe || ($avant && ! $info->expireLe->gt($avant))) {
                    throw new \DomainException('L\'échéance n\'a pas avancé chez le registraire : le renouvellement n\'est pas fait.');
                }

                $this->livrerRenouvellement($commande, $domaine, $info, $achat);
            }

            EvenementDomaine::noter('livree_a_la_main', 'agent', commande: $commande, userId: $userId);
        } finally {
            $verrou->release();
        }
    }

    /** Relit un transfert lancé : il dure plusieurs jours et rien ne nous prévient. */
    public function suivreTransfert(CommandeDomaine $commande): void
    {
        // Même verrou que l'exécution et l'annulation, puis relecture : la
        // commande a pu être annulée depuis que la tournée a chargé son lot.
        Cache::lock('domaine:'.$commande->nom, 300)->get(function () use ($commande) {
            $this->relireTransfert($commande->refresh());
        });
    }

    private function relireTransfert(CommandeDomaine $commande): void
    {
        if ($commande->statut !== 'transfert_en_cours') {
            return;
        }

        $depuis = $commande->en_cours_depuis ?? $commande->updated_at;

        if ($commande->registraire->environnement !== $commande->environnement) {
            $this->commandes->bloquer($commande, 'Le registraire a changé de mode (test/production) pendant ce transfert.');

            return;
        }

        if ($depuis->lt(now()->subDays(config('domaines.transfert_jours_max')))) {
            $this->commandes->bloquer($commande, 'Ce transfert dure anormalement longtemps. À contrôler chez le registraire.');

            return;
        }

        $api = $commande->registraire->api();
        $etat = $api->etatTransfert($commande->nom);
        $info = $etat === 'termine' ? $api->trouver($commande->nom) : null;

        if ($etat === null || ($etat === 'termine' && ! $info)) {
            // Peut n'être qu'un décalage entre deux serveurs : un jour de délai.
            if ($depuis->lt(now()->subDay())) {
                $this->commandes->bloquer($commande, 'Le registraire ne retrouve plus ce transfert ou le domaine transféré.');
            }
        } elseif ($info) {
            try {
                $this->livrerDomaine($commande, $api, $info, new ResultatAchat(null, null, $info));
            } catch (\DomainException $e) {
                $this->commandes->bloquer($commande, $e->getMessage());
            }
        } elseif ($etat === 'echoue' || $etat === 'action_requise') {
            $this->commandes->bloquer($commande, $etat === 'echoue'
                ? 'Le transfert a échoué ou a été annulé.'
                : 'Le transfert attend une action : domaine verrouillé, refus, ou nouveau code nécessaire.');
        }
    }

    private function transfertLance(CommandeDomaine $commande, ResultatAchat $achat): void
    {
        $commande->update([
            'statut' => 'transfert_en_cours', 'motif' => null, 'en_cours_depuis' => now(),
            'appel_lance_le' => $commande->appel_lance_le ?? now(),
            'cout_reel' => $achat->cout ?? $commande->cout_reel,
            'reference_registraire' => $achat->reference ?? $commande->reference_registraire,
        ]);
        EvenementDomaine::noter('transfert_lance', 'systeme', commande: $commande);
        $this->alertes->transfertLance($commande);
    }

    private function livrerDomaine(
        CommandeDomaine $commande,
        RegistrairePilote $api,
        InfoDomaine $info,
        ResultatAchat $achat,
    ): void {
        DB::transaction(function () use ($commande, $info, $achat) {
            $domaine = Domaine::lockForUpdate()->where('nom', $commande->nom)->first();

            // Déjà géré pour un client : l'attribuer à cette commande le
            // retirerait à son titulaire.
            if ($domaine?->statut === 'actif'
                && ! ($domaine->environnement === 'test' && $commande->environnement === 'production')) {
                throw new \DomainException('Ce domaine est déjà rattaché à un client.');
            }

            // Un nom « sorti » puis racheté, ou acheté en test puis pour de vrai,
            // reprend sa ligne, au nouveau client.
            $domaine ??= new Domaine(['nom' => $commande->nom]);
            $domaine->fill([
                'extension' => $commande->extension,
                'client_id' => $commande->client_id,
                'registraire_id' => $commande->registraire_id,
                'environnement' => $commande->environnement,
                'statut' => 'actif',
            ]);
            $domaine->appliquer($info);

            $commande->domaine_id = $domaine->id;
            $this->clore($commande, $achat);
        });

        if ($info->renouvellementAuto || $commande->type === 'transfert') {
            // Sans cela, le registraire débiterait GOVIBE chaque année, que le
            // client ait payé ou non.
            try {
                $api->couperRenouvellementAuto($commande->nom);
            } catch (RegistraireException $e) {
                EvenementDomaine::noter('renouvellement_auto_non_coupe', 'systeme', commande: $commande,
                    donnees: ['motif' => $e->getMessage()]);
            }
        }

        $this->alertes->domaineLivre($commande->refresh());
    }

    private function livrerRenouvellement(
        CommandeDomaine $commande,
        Domaine $domaine,
        ?InfoDomaine $info,
        ResultatAchat $achat,
    ): void {
        DB::transaction(function () use ($commande, $domaine, $info, $achat) {
            if ($info) {
                $domaine->appliquer($info);
            }

            $this->clore($commande, $achat);
        });

        $this->alertes->domaineLivre($commande->refresh());
    }

    private function clore(CommandeDomaine $commande, ResultatAchat $achat): void
    {
        $commande->fill([
            'statut' => 'livree',
            'motif' => null,
            'en_cours_depuis' => null,
            'prochaine_tentative_le' => null,
            'cout_reel' => $achat->cout ?? $commande->cout_reel,
            'reference_registraire' => $achat->reference ?? $commande->reference_registraire,
            // Le code ne sert plus à rien, et ne doit pas traîner en base.
            'code_transfert' => null,
        ])->save();

        EvenementDomaine::noter('livree', 'systeme', commande: $commande, donnees: ['type' => $commande->type]);
    }

    /** La première commande qui a envoyé un achat pour ce nom le garde. */
    private function refuserSiAutreCommandeLancee(CommandeDomaine $commande): void
    {
        $autre = CommandeDomaine::engagees()
            ->where('nom', $commande->nom)->where('environnement', $commande->environnement)
            ->where('type', '!=', 'renouvellement')->whereNotNull('appel_lance_le')
            ->whereKeyNot($commande->id)->value('reference');

        if ($autre && $commande->type !== 'renouvellement') {
            throw new \DomainException("La commande {$autre} est déjà en cours chez le registraire pour ce domaine.");
        }
    }

    private function refuserSiPerte(CommandeDomaine $commande, bool $premium, ?float $cout): void
    {
        if ($premium) {
            throw new \DomainException('Nom premium : son prix se traite à la main.');
        }

        if ($cout === null || $cout > (float) $commande->prix_ht) {
            throw new \DomainException($cout === null
                ? 'Le registraire ne vend pas cette extension en ce moment.'
                : "Vente à perte évitée : coût {$cout} USD, prix payé {$commande->prix_ht} {$commande->devise}.");
        }
    }

    private function surEchec(CommandeDomaine $commande, RegistraireException $e): void
    {
        if ($e->nature === RegistraireException::REFUS
            || $commande->tentatives >= config('domaines.tentatives_max')) {
            $this->commandes->bloquer($commande, $e->getMessage());

            return;
        }

        // 1, 4, 9, 16… minutes : de quoi laisser passer une maintenance courte.
        $commande->update([
            'statut' => 'payee',
            'motif' => mb_substr($e->getMessage(), 0, 500),
            'en_cours_depuis' => null,
            'prochaine_tentative_le' => now()->addMinutes($commande->tentatives ** 2),
        ]);
    }
}
