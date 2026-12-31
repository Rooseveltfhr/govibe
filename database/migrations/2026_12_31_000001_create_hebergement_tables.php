<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serveurs_hebergement', function (Blueprint $table) {
            $table->id();
            $table->string('pilote', 20)->default('directadmin');
            $table->string('nom', 80);
            $table->string('hote', 190);
            $table->unsignedSmallInteger('port')->default(2222);
            $table->string('utilisateur', 60);
            // Chiffrée : une base copiée ne livre pas les sites des clients.
            $table->text('cle')->nullable();
            $table->string('ip', 45);
            $table->string('ns1', 190);
            $table->string('ns2', 190);
            $table->unsignedInteger('capacite')->nullable();
            $table->boolean('actif')->default(false);
            $table->timestamp('teste_le')->nullable();
            $table->timestamps();
        });

        Schema::table('plans', function (Blueprint $table) {
            // Nom du « package » DirectAdmin qui porte les limites du plan.
            // Vide : la mise en service reste manuelle.
            $table->string('forfait_serveur', 60)->nullable();
        });

        Schema::create('comptes_hebergement', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('serveur_id')->constrained('serveurs_hebergement')->restrictOnDelete();
            // Uniques : ni une commande ni un abonnement n'ouvrent deux comptes.
            $table->foreignId('commande_id')->nullable()->unique()->constrained('commandes_abonnement')->nullOnDelete();
            $table->foreignId('abonnement_id')->nullable()->unique()->constrained('abonnements')->nullOnDelete();
            $table->string('identifiant', 16);
            $table->string('domaine', 190)->index();
            $table->string('forfait', 60);
            $table->string('email', 190);
            // Gardé quelques jours, le temps que le client le lise.
            $table->text('mot_de_passe')->nullable();
            $table->string('jeton_acces', 64)->nullable()->unique();
            $table->string('statut', 12)->default('a_creer');
            $table->string('motif', 500)->nullable();
            // Un agent a vérifié que le domaine est bien celui du client.
            $table->boolean('confirme')->default(false);
            // C'est le domaine qui fait douter, et non une panne du serveur.
            $table->boolean('domaine_douteux')->default(false);
            // La création a été demandée au serveur : le compte existe peut-être.
            $table->timestamp('appele_le')->nullable();
            // Suspension ou réouverture sans réponse : l'état réel est inconnu.
            $table->boolean('a_relire')->default(false);
            $table->unsignedTinyInteger('tentatives')->default(0);
            $table->timestamp('prochaine_tentative_le')->nullable();
            $table->timestamp('en_cours_depuis')->nullable();
            $table->timestamp('cree_le')->nullable();
            // Dernier envoi réussi du lien d'accès : il ouvre pour quelques jours.
            $table->timestamp('acces_le')->nullable();
            $table->timestamp('suspendu_le')->nullable();
            $table->timestamps();

            $table->unique(['serveur_id', 'identifiant']);
            $table->index(['statut', 'prochaine_tentative_le']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comptes_hebergement');
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('forfait_serveur'));
        Schema::dropIfExists('serveurs_hebergement');
    }
};
