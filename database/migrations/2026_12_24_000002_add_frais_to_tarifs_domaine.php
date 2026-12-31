<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ce que GOVIBE ajoute au coût du fournisseur. Vide : prix fixe.
        Schema::table('tarifs_domaine', function (Blueprint $table) {
            $table->decimal('frais_enregistrement', 10, 2)->nullable();
            $table->decimal('frais_renouvellement', 10, 2)->nullable();
            $table->decimal('frais_transfert', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tarifs_domaine', function (Blueprint $table) {
            $table->dropColumn(['frais_enregistrement', 'frais_renouvellement', 'frais_transfert']);
        });
    }
};
