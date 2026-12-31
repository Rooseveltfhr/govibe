<?php

namespace App\Services;

use App\Models\Abonnement;
use App\Models\Client;
use App\Models\CommandeAbonnement;
use App\Models\CompteHebergement;
use App\Models\EvenementAbonnement;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Paiement;
use App\Models\Plan;
use App\Models\TauxChange;
use App\Services\Factures\AlerteFacture;
use App\Services\Factures\ReglementFacture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AbonnementService
{
    public function __construct(private AlerteFacture $alertes) {}

    /**
     * Souscrit un client à un plan.
     *
     * Le prix, la devise et le taux de taxe sont copiés maintenant : un tarif
     * révisé le mois prochain ne réécrit pas ce contrat.
     */
    public function souscrire(
        Client $client,
        Plan $plan,
        string $cycle = 'mensuel',
        ?Carbon $debut = null,
        array $tarifGele = [],
    ): Abonnement {
        $debut = ($debut ?? now())->startOfDay();

        // Un tarif déjà annoncé au client prime sur le catalogue : une commande
        // payée hier ne se réévalue pas au prix révisé ce matin.
        $prix = $tarifGele['prix_unitaire'] ?? $plan->prixPour($cycle);

        if ($prix === null) {
            throw new \InvalidArgumentException(
                "Le plan « {$plan->nom} » n'a pas de tarif pour un cycle {$cycle}."
            );
        }

        // Dernier jour de l'essai, le premier compris : un essai de 14 jours
        // couvre 14 jours, pas 15. Le décalage d'un jour se répète sur chaque
        // souscription.
        $essaiFin = $plan->essai_jours > 0
            ? $debut->copy()->addDays($plan->essai_jours - 1)
            : null;

        // Pendant l'essai, rien n'est facturé : la première échéance tombe à
        // la fin de l'essai, pas au premier jour.
        $premiereFacture = $essaiFin ? $essaiFin->copy()->addDay() : $debut->copy();

        $abonnement = Abonnement::create([
            'reference' => Abonnement::genererReference(),
            'client_id' => $client->id,
            'plan_id' => $plan->id,
            'service' => $plan->service,
            'plan_nom' => $plan->nom,
            'statut' => $essaiFin ? 'essai' : 'actif',
            'cycle' => $cycle,
            'prix_unitaire' => $prix,
            'devise' => $tarifGele['devise'] ?? $plan->devise,
            'tca_taux' => $tarifGele['tca_taux'] ?? $plan->tca_taux,
            // Gelé à la souscription, comme le prix.
            'taux_change_htg' => TauxChange::actuel($tarifGele['devise'] ?? $plan->devise, 'HTG'),

            'date_debut' => $debut,
            'essai_fin' => $essaiFin,
            'periode_debut' => $debut,
            'periode_fin' => $essaiFin ?: null,
            'date_prochaine_facture' => $premiereFacture,
            'renouvellement_auto' => true,
        ]);

        $this->tracer($abonnement, 'souscription', null, $abonnement->statut, 'systeme');

        return $abonnement;
    }

    /**
     * Transforme une commande du site en abonnement facturable.
     *
     * Le client est créé ou retrouvé ici : une commande se passe sans compte,
     * mais un abonnement a besoin d'un titulaire à facturer.
     *
     * Deux garde-fous, parce que le bouton est dans l'ERP et qu'un agent peut
     * cliquer deux fois : la commande déjà activée rend son abonnement sans en
     * créer un second, et une commande impayée n'active rien — sauf si le plan
     * comporte un essai, qui est justement le service rendu avant paiement.
     */
    public function activerCommande(CommandeAbonnement $commande, ?int $userId = null): Abonnement
    {
        if ($commande->estActivee()) {
            return $commande->abonnement;
        }

        $plan = $commande->plan_id ? Plan::find($commande->plan_id) : null;

        if (! $plan) {
            throw new \DomainException(
                "Le plan de la commande {$commande->reference} n'existe plus dans le catalogue : "
                .'recréez-le avant de mettre le service en route.'
            );
        }

        if (! $commande->estPayee() && $plan->essai_jours < 1) {
            throw new \DomainException(
                "La commande {$commande->reference} n'est pas réglée. "
                .'Constatez le paiement avant de mettre le service en route.'
            );
        }

        return DB::transaction(function () use ($commande, $plan, $userId) {
            // Relu sous verrou : deux agents sur la même fiche ne doivent pas
            // produire deux contrats pour une commande.
            $commande = CommandeAbonnement::lockForUpdate()->find($commande->id);

            if ($commande->estActivee()) {
                return $commande->abonnement;
            }

            if ($commande->statut === 'annulee') {
                throw new \DomainException("La commande {$commande->reference} est annulée.");
            }

            if (! $commande->estPayee() && $plan->essai_jours < 1) {
                throw new \DomainException("La commande {$commande->reference} n'est plus marquée comme réglée.");
            }

            // « En cours de mise en service » ne dit pas que l'argent est là : il
            // faut un paiement confirmé, ou un agent qui a constaté le règlement.
            $reglee = $commande->payee_le !== null || $commande->paiement?->estReussi();
            $client = $this->clientDeLaCommande($commande);

            $abonnement = $this->souscrire($client, $plan, $commande->cycle, null, [
                'prix_unitaire' => (float) $commande->prix_unitaire,
                'devise' => $commande->devise,
                'tca_taux' => (float) $commande->tca_taux,
            ]);

            $commande->forceFill([
                'client_id' => $client->id,
                'abonnement_id' => $abonnement->id,
                'statut' => 'livree',
                'traitee_par' => $userId,
                'traitee_le' => now(),
            ])->save();

            // Sans ce lien, un hébergement ne suivrait jamais l'abonnement.
            CompteHebergement::where('commande_id', $commande->id)->where('statut', '!=', 'annule')
                ->whereNull('abonnement_id')->update(['abonnement_id' => $abonnement->id]);

            $this->tracer($abonnement, 'commande_activee', null, $abonnement->statut,
                $userId ? 'agent' : 'systeme', $userId, ['commande' => $commande->reference]);

            // La commande réglée couvre la première période : sa facture naît
            // soldée, tout de suite, ou à la fin de l'essai s'il y en a un.
            if ($reglee) {
                $abonnement->forceFill([
                    'premiere_periode_reglee_par' => $commande->passerelle_nom ?: 'Commande '.$commande->reference,
                ])->save();
                $this->facturer($abonnement);
            }

            return $abonnement->refresh();
        });
    }

    /**
     * Le paiement d'une commande déjà mise en service, pendant l'essai le plus
     * souvent : il couvre la première période, facturée ou non.
     */
    public function constaterCommandeReglee(CommandeAbonnement $commande, Paiement $paiement): void
    {
        DB::transaction(function () use ($commande, $paiement) {
            $abonnement = Abonnement::lockForUpdate()->find($commande->abonnement_id);

            if (! $abonnement) {
                return;
            }

            $premiere = Invoice::where('abonnement_id', $abonnement->id)
                ->whereDate('periode_debut', $abonnement->premierePeriode())->first();

            if ($premiere?->status === 'paid' && $premiere->paiement_id === null) {
                // Un agent avait constaté ce même règlement avant de valider la
                // transaction : on les relie, il n'y a rien en trop.
                $premiere->forceFill(['paiement_id' => $paiement->id])->save();
            } elseif ($premiere) {
                app(ReglementFacture::class)->constater($premiere, $paiement);
            } elseif ($abonnement->date_prochaine_facture?->isSameDay($abonnement->premierePeriode())) {
                $abonnement->forceFill(['premiere_periode_reglee_par' => $paiement->passerelle_nom ?: $paiement->reference])->save();
            } else {
                // Résilié pendant l'essai : cet argent ne règle plus rien.
                $this->alertes->sansObjet($abonnement, $paiement);
            }
        });
    }

    /**
     * Le client à facturer : celui déjà rattaché, sinon celui qui porte la même
     * adresse, sinon un nouveau.
     */
    private function clientDeLaCommande(CommandeAbonnement $commande): Client
    {
        if ($commande->client_id && $client = Client::find($commande->client_id)) {
            return $client;
        }

        return app(DossierClient::class)->trouverOuCreer(
            $commande->email,
            $commande->nom_complet,
            $commande->entreprise,
            $commande->whatsapp,
            'Commande en ligne — '.$commande->service_libelle,
        );
    }

    /**
     * Émet la facture de la période à venir et avance l'échéance.
     *
     * Idempotent par période : rejouer la tâche le même jour ne produit pas
     * une seconde facture pour la même période.
     */
    public function facturer(Abonnement $abonnement, ?Carbon $aujourdhui = null): ?Invoice
    {
        $aujourdhui = ($aujourdhui ?? now())->startOfDay();

        return DB::transaction(function () use ($abonnement, $aujourdhui) {
            $abonnement = Abonnement::lockForUpdate()->find($abonnement->id);

            if (! $abonnement->estEnService() || ! $abonnement->renouvellement_auto) {
                return null;
            }

            $debut = $abonnement->date_prochaine_facture
                ? $abonnement->date_prochaine_facture->copy()
                : $aujourdhui->copy();

            // Une période qui n'a pas commencé ne se facture pas. Sans ce
            // garde-fou, rappeler la méthode encaisserait mois après mois
            // d'avance, chaque appel avançant l'échéance d'un cran.
            if ($debut->greaterThan($aujourdhui)) {
                return null;
            }

            $fin = $abonnement->finDePeriode($debut);

            $existante = Invoice::where('abonnement_id', $abonnement->id)
                ->whereDate('periode_debut', $debut)
                ->first();

            if ($existante) {
                return $existante;
            }

            $ht = $abonnement->montant_ht;
            $taxe = $abonnement->montant_taxe;
            $ttc = $abonnement->montant_ttc;

            // Le taux est gelé ici : le client règle ce qui est écrit sur la
            // facture, même s'il paie trois jours plus tard.
            $taux = TauxChange::actuel($abonnement->devise, 'HTG');

            $origine = CommandeAbonnement::where('abonnement_id', $abonnement->id)->first();

            $facture = Invoice::create([
                'reference' => $this->referenceFacture(),
                'client_id' => $abonnement->client_id,
                'abonnement_id' => $abonnement->id,
                'subtotal' => $ht,
                'tax_rate' => $abonnement->tca_taux,
                'tax_amount' => $taxe,
                'discount' => 0,
                'total' => $ttc,
                'status' => 'sent',
                'issued_date' => $aujourdhui,
                'due_date' => $aujourdhui->copy()->addDays(7),
                'periode_debut' => $debut,
                'periode_fin' => $fin,
                'devise' => $abonnement->devise,
                'taux_change' => $taux,
                'montant_converti' => $taux ? round($ttc * $taux, 2) : null,
                'devise_convertie' => $taux && $abonnement->devise !== 'HTG' ? 'HTG' : null,
                'marque' => $origine?->marque,
                'langue' => $origine?->langue,
            ]);

            InvoiceItem::create([
                'invoice_id' => $facture->id,
                'description' => sprintf(
                    '%s — %s, du %s au %s',
                    $abonnement->plan_nom,
                    $abonnement->cycle_libelle,
                    $debut->format('d/m/Y'),
                    $fin->format('d/m/Y')
                ),
                'quantity' => 1,
                'unit_price' => $ht,
                'total' => $ht,
            ]);

            $abonnement->forceFill([
                'statut' => $abonnement->statut === 'essai' ? 'actif' : $abonnement->statut,
                'periode_debut' => $debut,
                'periode_fin' => $fin,
                'date_prochaine_facture' => $fin->copy()->addDay(),
            ])->save();

            $this->tracer($abonnement, 'facture_emise', null, $abonnement->statut, 'systeme', null, [
                'facture' => $facture->reference,
                'periode' => $debut->toDateString().' → '.$fin->toDateString(),
            ]);

            if ($moyen = $abonnement->premiere_periode_reglee_par) {
                $abonnement->forceFill(['premiere_periode_reglee_par' => null])->save();
                $regle = $origine?->paiement;
                $this->encaisser($facture, $regle?->estReussi() ? $regle : null, $moyen);
            } else {
                $this->alertes->emise($facture);
            }

            return $facture;
        });
    }

    /**
     * Constate le règlement d'une facture d'abonnement.
     *
     * Un abonnement en retard redevient actif. Un abonnement suspendu ne se
     * réactive seul que s'il a un hébergement automatique ; pour le reste, c'est
     * une décision d'exploitation.
     */
    public function encaisser(Invoice $facture, ?Paiement $paiement = null, ?string $moyen = null): void
    {
        DB::transaction(function () use ($facture, $paiement, $moyen) {
            // Relue sous verrou : un agent et la passerelle peuvent constater
            // le même règlement au même instant.
            if (Invoice::lockForUpdate()->find($facture->id)?->status === 'paid') {
                $facture->refresh();

                return;
            }

            $facture->forceFill([
                'status' => 'paid',
                'paid_at' => now(),
                'payment_method' => $paiement?->passerelle_nom ?? $moyen ?? $facture->payment_method,
                'paiement_id' => $paiement?->id,
            ])->save();

            $this->alertes->reglee($facture, $paiement);
            $abonnement = $facture->abonnement_id ? Abonnement::find($facture->abonnement_id) : null;

            // Une facture réglée sur deux ne régularise pas le compte.
            $resteDu = $abonnement && Invoice::where('abonnement_id', $abonnement->id)
                ->whereIn('status', ['sent', 'overdue'])->whereDate('due_date', '<', today())->exists();

            $avant = $abonnement?->statut;

            if (! $resteDu && ($avant === 'en_retard' || ($avant === 'suspendu' && $this->seRouvreSeul($abonnement)))) {
                $jours = $avant === 'suspendu' ? $this->prolongerApresCoupure($abonnement) : 0;
                $abonnement->forceFill(['statut' => 'actif'])->save();
                $this->tracer($abonnement, 'regularisation', $avant, 'actif', 'systeme', null, $jours ? ['jours_prolonges' => $jours] : []);
            } elseif ($avant === 'suspendu') {
                $this->alertes->suspenduRegle($abonnement, $facture);
            }
        });
    }

    private function seRouvreSeul(Abonnement $abonnement): bool
    {
        return $abonnement->suspenduPourImpaye() && $abonnement->compteHebergement()->whereNotNull('cree_le')->exists();
    }

    /**
     * Les jours de coupure ne se facturent pas : la période payée est prolongée
     * d'autant, et la prochaine facture recule avec elle.
     */
    private function prolongerApresCoupure(Abonnement $abonnement): int
    {
        $jours = (int) $abonnement->derniereSuspension()->created_at->copy()->startOfDay()->diffInDays(today());

        if ($jours > 0) {
            $abonnement->forceFill([
                'periode_fin' => $abonnement->periode_fin?->copy()->addDays($jours),
                'date_prochaine_facture' => $abonnement->date_prochaine_facture?->copy()->addDays($jours),
                // Résilié avant la coupure : il a droit aux mêmes jours.
                'resiliation_effective_le' => $abonnement->resiliation_effective_le?->copy()->addDays($jours),
            ]);
        }

        return $jours;
    }

    /**
     * Passe en retard les abonnements dont la facture a dépassé l'échéance,
     * puis suspend ceux qui dépassent le délai de grâce.
     *
     * Deux temps volontairement : couper le service d'un client sans l'avoir
     * relancé se paie en litige, parfois en perte de données.
     */
    public function releverLesImpayes(int $joursDeGrace = 14, ?Carbon $aujourdhui = null): array
    {
        $aujourdhui = ($aujourdhui ?? now())->startOfDay();
        $enRetard = 0;
        $suspendus = 0;

        $impayees = Invoice::whereNotNull('abonnement_id')
            ->whereNotIn('status', ['paid', 'cancelled'])
            ->whereDate('due_date', '<', $aujourdhui)
            ->get();

        foreach ($impayees as $facture) {
            $abonnement = Abonnement::find($facture->abonnement_id);

            if (! $abonnement || ! $abonnement->estEnService() || $facture->reglementEnCours()) {
                continue;
            }

            $joursDeRetard = $facture->due_date->diffInDays($aujourdhui);

            if ($joursDeRetard >= $joursDeGrace && $abonnement->statut !== 'suspendu') {
                $avant = $abonnement->statut;
                $abonnement->forceFill(['statut' => 'suspendu'])->save();
                $this->tracer($abonnement, 'suspension', $avant, 'suspendu', 'systeme', null, [
                    'facture' => $facture->reference,
                    'jours_de_retard' => $joursDeRetard,
                ]);
                $suspendus++;
            } elseif ($abonnement->statut === 'actif') {
                $abonnement->forceFill(['statut' => 'en_retard'])->save();
                $this->tracer($abonnement, 'retard_constate', 'actif', 'en_retard', 'systeme', null, [
                    'facture' => $facture->reference,
                ]);
                $enRetard++;
            }
        }

        // La facture le dit aussi, abonnement ou non : le client et l'équipe
        // voient ce qui est en retard sans comparer des dates.
        Invoice::where('status', 'sent')->whereDate('due_date', '<', $aujourdhui)->update(['status' => 'overdue']);

        return ['en_retard' => $enRetard, 'suspendus' => $suspendus];
    }

    /**
     * Résilier n'est pas couper : le service va au bout de la période déjà
     * payée, et le renouvellement s'arrête.
     */
    public function resilier(Abonnement $abonnement, string $motif, ?int $userId = null): Abonnement
    {
        $avant = $abonnement->statut;

        $abonnement->forceFill([
            'renouvellement_auto' => false,
            'resilie_le' => now(),
            'resiliation_effective_le' => $abonnement->periode_fin ?: now()->toDateString(),
            'motif_resiliation' => $motif,
            'date_prochaine_facture' => null,
        ])->save();

        $this->tracer($abonnement, 'resiliation', $avant, $abonnement->statut, $userId ? 'agent' : 'systeme', $userId, [
            'motif' => $motif,
        ]);

        return $abonnement;
    }

    /** Un client résilié revient : la facturation reprend après ce qu'il a déjà payé. */
    public function reprendre(Abonnement $abonnement, ?int $userId = null): Abonnement
    {
        return DB::transaction(function () use ($abonnement, $userId) {
            $abonnement = Abonnement::lockForUpdate()->find($abonnement->id);

            if ($abonnement->renouvellement_auto) {
                throw new \DomainException('Cet abonnement n\'est pas résilié.');
            }

            if (Invoice::where('abonnement_id', $abonnement->id)->whereIn('status', ['sent', 'overdue'])->exists()) {
                throw new \DomainException('Une facture reste à régler : encaissez-la ou annulez-la avant de reprendre.');
            }

            $avant = $abonnement->statut;
            $suite = $abonnement->periode_fin?->copy()->addDay();

            $abonnement->forceFill([
                'statut' => 'actif', 'renouvellement_auto' => true, 'resilie_le' => null, 'resiliation_effective_le' => null, 'motif_resiliation' => null,
                'date_prochaine_facture' => $suite?->isFuture() ? $suite : today(),
            ])->save();
            $this->tracer($abonnement, 'reprise', $avant, 'actif', $userId ? 'agent' : 'systeme', $userId);

            return $abonnement;
        });
    }

    public function changerStatut(Abonnement $abonnement, string $statut, ?int $userId = null): Abonnement
    {
        $avant = $abonnement->statut;
        $abonnement->forceFill(['statut' => $statut])->save();

        $this->tracer($abonnement, 'changement_statut', $avant, $statut, $userId ? 'agent' : 'systeme', $userId);

        return $abonnement;
    }

    private function referenceFacture(): string
    {
        do {
            $reference = 'FA-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (Invoice::where('reference', $reference)->exists());

        return $reference;
    }

    private function tracer(
        Abonnement $abonnement,
        string $type,
        ?string $avant,
        ?string $apres,
        string $source,
        ?int $userId = null,
        array $donnees = [],
    ): void {
        EvenementAbonnement::create([
            'abonnement_id' => $abonnement->id,
            'type' => $type,
            'statut_avant' => $avant,
            'statut_apres' => $apres,
            'source' => $source,
            'user_id' => $userId,
            'donnees' => $donnees ?: null,
        ]);
    }
}
