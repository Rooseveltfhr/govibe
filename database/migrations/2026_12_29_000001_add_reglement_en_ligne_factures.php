<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Régler une facture depuis l'espace client. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // Le paiement qui l'a soldée : un second, arrivé après, se reconnaît
            // et se rembourse au lieu de passer inaperçu.
            $table->foreignId('paiement_id')->nullable()->after('payment_method')
                ->constrained('paiements')->nullOnDelete();
            $table->string('marque', 20)->nullable()->after('paiement_id');
            $table->string('langue', 5)->nullable()->after('marque');
        });

        // La page d'où le client est parti payer : c'est là qu'il revient.
        Schema::table('paiements', function (Blueprint $table) {
            $table->string('marque', 20)->nullable();
            $table->string('langue', 5)->nullable();
        });

        // Une commande réglée couvre sa première période. Sans cette trace, la
        // tournée de facturation la réclamait une seconde fois au client.
        Schema::table('abonnements', function (Blueprint $table) {
            $table->string('premiere_periode_reglee_par', 120)->nullable()->after('renouvellement_auto');
        });

        // Quand le règlement a été constaté : « en traitement » ne le dit pas.
        Schema::table('commandes_abonnement', function (Blueprint $table) {
            $table->timestamp('payee_le')->nullable()->after('traitee_le');
        });

        $this->reprendreLesCommandesDejaPayees();
    }

    /**
     * Seulement là où un paiement confirmé prouve que la commande est réglée, et
     * seulement pour la première période : un mois de plus serait un mois offert.
     */
    private function reprendreLesCommandesDejaPayees(): void
    {
        DB::table('commandes_abonnement')->where('statut', 'paiement_recu')->update(['payee_le' => DB::raw('updated_at')]);

        $jour = fn (?string $d) => $d ? substr($d, 0, 10) : null;

        DB::table('commandes_abonnement')
            ->join('paiements', 'paiements.id', '=', 'commandes_abonnement.paiement_id')
            ->join('abonnements', 'abonnements.id', '=', 'commandes_abonnement.abonnement_id')
            ->where('paiements.statut', 'reussi')
            ->orderBy('commandes_abonnement.id')
            ->select('abonnements.id as abonnement', 'abonnements.reference', 'abonnements.statut', 'abonnements.date_debut',
                'abonnements.essai_fin', 'abonnements.date_prochaine_facture', 'commandes_abonnement.montant_ttc',
                'paiements.id', 'paiements.paye_le', 'paiements.passerelle_nom')
            ->get()
            ->each(function ($c) use ($jour) {
                $debut = $c->essai_fin ? Carbon::parse($c->essai_fin)->addDay()->toDateString() : $jour($c->date_debut);
                $premiere = DB::table('invoices')->where('abonnement_id', $c->abonnement)->whereDate('periode_debut', $debut)->first();

                if (! $premiere) {
                    if ($jour($c->date_prochaine_facture) === $debut) {
                        DB::table('abonnements')->where('id', $c->abonnement)
                            ->update(['premiere_periode_reglee_par' => $c->passerelle_nom ?: 'Commande']);
                    }

                    return;
                }

                if (! in_array($premiere->status, ['sent', 'overdue'], true) || abs($premiere->total - $c->montant_ttc) >= 0.01) {
                    return;
                }

                DB::table('invoices')->where('id', $premiere->id)->update(['status' => 'paid',
                    'paid_at' => $c->paye_le, 'payment_method' => $c->passerelle_nom, 'paiement_id' => $c->id]);

                $resteDu = DB::table('invoices')->where('abonnement_id', $c->abonnement)
                    ->whereIn('status', ['sent', 'overdue'])->whereDate('due_date', '<', now()->toDateString())->exists();

                if ($c->statut === 'en_retard' && ! $resteDu) {
                    DB::table('abonnements')->where('id', $c->abonnement)->update(['statut' => 'actif']);
                } elseif ($c->statut === 'suspendu') {
                    // Rétablir un service reste une décision d'équipe : elle a la
                    // liste dans l'ERP, et la référence dans le journal.
                    Log::warning("Abonnement {$c->reference} suspendu alors que sa commande était payée : à rétablir.");
                    DB::table('evenements_abonnement')->insert(['abonnement_id' => $c->abonnement, 'type' => 'a_retablir',
                        'statut_avant' => 'suspendu', 'statut_apres' => 'suspendu', 'source' => 'systeme', 'created_at' => now()]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('commandes_abonnement', fn (Blueprint $table) => $table->dropColumn('payee_le'));
        Schema::table('abonnements', fn (Blueprint $table) => $table->dropColumn('premiere_periode_reglee_par'));
        Schema::table('paiements', fn (Blueprint $table) => $table->dropColumn(['marque', 'langue']));
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paiement_id');
            $table->dropColumn(['marque', 'langue']);
        });
    }
};
