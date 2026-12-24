<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['commandes_abonnement', 'commandes_domaine'] as $commandes) {
            Schema::table($commandes, function (Blueprint $table) {
                // Le site et la langue de l'achat : les messages suivants les gardent.
                $table->string('marque', 20)->default('govibe');
                $table->string('langue', 2)->default('fr');
            });
        }

        Schema::table('plans', function (Blueprint $table) {
            // {"en": {"nom", "description", "fonctionnalites"}, "es": {...}}
            $table->json('traductions')->nullable();
        });

        foreach ([
            'email-pro' => ['Business email', 'Correo empresarial'],
            'certificat-ssl' => ['SSL certificate', 'Certificado SSL'],
        ] as $slug => [$en, $es]) {
            DB::table('plans')->where('slug', $slug)
                ->update(['traductions' => json_encode(['en' => ['nom' => $en], 'es' => ['nom' => $es]])]);
        }
    }

    public function down(): void
    {
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('traductions'));

        foreach (['commandes_abonnement', 'commandes_domaine'] as $commandes) {
            Schema::table($commandes, fn (Blueprint $table) => $table->dropColumn(['marque', 'langue']));
        }
    }
};
