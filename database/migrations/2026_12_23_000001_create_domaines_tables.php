<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registraires', function (Blueprint $table) {
            $table->id();
            $table->string('pilote', 40)->unique();
            $table->string('nom', 80);
            $table->string('environnement', 12)->default('test');
            // Chiffré au repos, comme les clés des passerelles de paiement.
            $table->text('identifiants')->nullable();
            $table->boolean('actif')->default(false);
            $table->decimal('solde', 12, 2)->nullable();
            $table->decimal('solde_alerte', 12, 2)->default(0);
            $table->timestamp('solde_verifie_le')->nullable();
            $table->timestamps();
        });

        Schema::create('tarifs_domaine', function (Blueprint $table) {
            $table->id();
            $table->string('extension', 63)->unique();
            $table->foreignId('registraire_id')->constrained('registraires')->cascadeOnDelete();

            // Prix de vente, pour douze mois.
            $table->decimal('prix_enregistrement', 10, 2)->nullable();
            $table->decimal('prix_renouvellement', 10, 2)->nullable();
            $table->decimal('prix_transfert', 10, 2)->nullable();
            $table->string('devise', 8)->default('USD');
            $table->decimal('tca_taux', 5, 2)->default(0);

            // Coûts relus chez le registraire, jamais saisis à la main.
            $table->decimal('cout_enregistrement', 10, 2)->nullable();
            $table->decimal('cout_renouvellement', 10, 2)->nullable();
            $table->decimal('cout_transfert', 10, 2)->nullable();
            $table->timestamp('couts_verifies_le')->nullable();

            $table->boolean('actif')->default(false);
            $table->unsignedInteger('ordre')->default(0);
            $table->timestamps();

            $table->index(['actif', 'ordre']);
        });

        Schema::create('domaines', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // Unique : un nom ne peut appartenir qu'à un seul client.
            $table->string('nom', 253)->unique();
            $table->string('extension', 63);
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('registraire_id')->constrained('registraires')->restrictOnDelete();
            $table->string('environnement', 12);
            $table->string('statut', 20)->default('actif');
            $table->dateTime('expire_le')->nullable();
            $table->json('serveurs')->nullable();
            $table->boolean('verrouille')->default(true);
            $table->unsignedSmallInteger('dernier_rappel')->nullable();
            $table->timestamp('synchronise_le')->nullable();
            // Lectures de suite où le registraire ne connaît plus le domaine.
            $table->unsignedTinyInteger('absences')->default(0);
            $table->timestamps();

            $table->index(['client_id', 'statut']);
            $table->index(['statut', 'expire_le']);
            $table->index(['statut', 'synchronise_le']);
        });

        Schema::create('commandes_domaine', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('reference', 30)->unique();
            $table->string('type', 20);
            $table->string('nom', 253);
            $table->string('extension', 63);
            $table->unsignedTinyInteger('annees')->default(1);

            $table->foreignId('registraire_id')->constrained('registraires')->restrictOnDelete();
            // Gelé : une commande passée en test ne s'exécute jamais en
            // production, ni l'inverse.
            $table->string('environnement', 12);
            $table->foreignId('domaine_id')->nullable()->constrained('domaines')->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();

            $table->decimal('prix_ht', 10, 2);
            $table->decimal('tca_taux', 5, 2)->default(0);
            $table->decimal('montant_ttc', 12, 2);
            $table->string('devise', 8);
            $table->string('devise_paiement', 8);
            $table->decimal('taux_change', 14, 6)->nullable();
            $table->decimal('montant_a_payer', 14, 2);

            $table->string('nom_complet', 150);
            $table->string('entreprise', 150)->nullable();
            $table->string('email', 190);
            $table->string('whatsapp', 40);
            // Chiffrés : adresse personnelle du titulaire, et code qui suffit à
            // s'emparer d'un domaine.
            $table->text('titulaire')->nullable();
            $table->text('code_transfert')->nullable();

            $table->foreignId('passerelle_id')->nullable()->constrained('passerelles_paiement')->nullOnDelete();
            $table->string('passerelle_nom', 80)->nullable();
            $table->string('mode_paiement', 12)->nullable();
            $table->foreignId('paiement_id')->nullable()->constrained('paiements')->nullOnDelete();
            $table->foreignId('preuve_paiement_id')->nullable()->constrained('preuves_paiement')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();

            $table->string('statut', 24)->default('paiement_attente');
            $table->string('motif', 500)->nullable();

            // ── Exécution chez le registraire ────────────────────────────
            $table->uuid('cle_idempotence');
            $table->unsignedSmallInteger('tentatives')->default(0);
            // Posé AVANT l'appel d'achat : s'il est rempli, l'achat a peut-être
            // eu lieu et ne doit pas être renvoyé à l'aveugle.
            $table->timestamp('appel_lance_le')->nullable();
            $table->timestamp('en_cours_depuis')->nullable();
            $table->timestamp('prochaine_tentative_le')->nullable();
            $table->dateTime('expiration_avant')->nullable();
            $table->decimal('cout_reel', 10, 2)->nullable();
            $table->string('reference_registraire', 60)->nullable();

            $table->foreignId('traitee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('traitee_le')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['statut', 'prochaine_tentative_le']);
            $table->index(['nom', 'statut']);
            $table->index('email');
        });

        Schema::create('evenements_domaine', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domaine_id')->nullable()->constrained('domaines')->cascadeOnDelete();
            $table->foreignId('commande_domaine_id')->nullable()->constrained('commandes_domaine')->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('source', 20);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('donnees')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['domaine_id', 'created_at']);
            $table->index(['commande_domaine_id', 'created_at']);
        });

        // Le registraire attend ses clés dans l'ERP. L'offre .com est posée au
        // tarif décidé (2 $ par mois, douze mois réglés d'avance) mais fermée :
        // elle ne s'ouvre qu'une fois le coût réel relu chez le registraire.
        $registraire = DB::table('registraires')->insertGetId([
            'pilote' => 'namecom', 'nom' => 'name.com', 'environnement' => 'test',
            'actif' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('tarifs_domaine')->insert([
            'extension' => 'com', 'registraire_id' => $registraire,
            'prix_enregistrement' => 24, 'prix_renouvellement' => 24,
            'devise' => 'USD', 'actif' => false, 'ordre' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('evenements_domaine');
        Schema::dropIfExists('commandes_domaine');
        Schema::dropIfExists('domaines');
        Schema::dropIfExists('tarifs_domaine');
        Schema::dropIfExists('registraires');
    }
};
