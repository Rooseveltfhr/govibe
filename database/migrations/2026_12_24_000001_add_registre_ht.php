<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le « .ht » se vend à la main, et « .net » et « .org » passent par name.com.
 *
 * Aucun prix n'est écrit ici : les trois extensions restent hors vente jusqu'à
 * ce que l'équipe saisisse les siens dans l'ERP.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('registraires')->insertOrIgnore([
            'pilote' => 'manuel', 'nom' => 'Registre .ht', 'environnement' => 'production',
            'actif' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (['net' => 'namecom', 'ht' => 'manuel', 'org' => 'namecom'] as $extension => $pilote) {
            $id = DB::table('registraires')->where('pilote', $pilote)->value('id');

            if ($id) {
                DB::table('tarifs_domaine')->insertOrIgnore([
                    'extension' => $extension, 'registraire_id' => $id, 'devise' => 'USD', 'actif' => false,
                    'ordre' => (int) DB::table('tarifs_domaine')->max('ordre') + 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Un domaine vendu garde son registraire : rien n'est retiré.
        $id = DB::table('registraires')->where('pilote', 'manuel')->value('id');

        if ($id && ! DB::table('domaines')->where('registraire_id', $id)->exists()
            && ! DB::table('commandes_domaine')->where('registraire_id', $id)->exists()) {
            DB::table('tarifs_domaine')->where('registraire_id', $id)->delete();
            DB::table('registraires')->where('id', $id)->delete();
        }
    }
};
