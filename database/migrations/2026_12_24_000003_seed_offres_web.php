<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les trois prix déjà arrêtés par la direction, en brouillon : l'équipe les
 * relit et les publie dans l'ERP.
 */
return new class extends Migration
{
    public function up(): void
    {
        $offres = [
            ['slug' => 'email-pro', 'service' => 'email_pro', 'nom' => 'E-mail professionnel', 'prix_mensuel' => 1.50, 'prix_annuel' => null],
            ['slug' => 'certificat-ssl', 'service' => 'ssl', 'nom' => 'Certificat SSL', 'prix_mensuel' => null, 'prix_annuel' => 4.99],
            ['slug' => 'dns-premium', 'service' => 'dns_premium', 'nom' => 'DNS premium', 'prix_mensuel' => null, 'prix_annuel' => 4.50],
        ];

        foreach ($offres as $offre) {
            DB::table('plans')->insertOrIgnore($offre + [
                'devise' => 'USD', 'actif' => false, 'ordre' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Une offre publiée a pu être vendue : seuls les brouillons partent.
        DB::table('plans')->whereIn('slug', ['email-pro', 'certificat-ssl', 'dns-premium'])
            ->where('actif', false)->delete();
    }
};
