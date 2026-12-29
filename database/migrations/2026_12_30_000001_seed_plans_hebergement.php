<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les trois plans d'hébergement web, en brouillon : les prix restent à
 * confronter au coût du serveur avant que l'équipe ne les publie dans l'ERP.
 */
return new class extends Migration
{
    private const SLUGS = ['hebergement-start', 'hebergement-business', 'hebergement-pro'];

    public function up(): void
    {
        // [nom, prix mensuel, prix annuel, sites, Go, adresses e-mail, sauvegarde quotidienne]
        $plans = [
            ['Start', 3.99, 39.90, 1, 10, 1, false],
            ['Business', 7.99, 79.90, 5, 30, 5, true],
            ['Pro', 14.99, 149.90, 20, 75, 20, true],
        ];

        foreach ($plans as $i => [$nom, $mois, $an, $sites, $go, $mails, $quotidienne]) {
            $s = $sites > 1 ? 's' : '';
            $m = $mails > 1;

            // insertOrIgnore : un plan déjà retouché dans l'ERP n'est pas écrasé.
            DB::table('plans')->insertOrIgnore([
                'slug' => self::SLUGS[$i],
                'service' => 'hebergement',
                'nom' => $nom,
                'prix_mensuel' => $mois,
                'prix_annuel' => $an,
                'devise' => 'USD',
                'fonctionnalites' => json_encode([
                    "{$sites} site{$s} web",
                    "{$go} Go d'espace SSD",
                    $m ? "{$mails} adresses e-mail professionnelles" : '1 adresse e-mail professionnelle',
                    'Certificat SSL inclus',
                    $quotidienne ? 'Sauvegarde chaque jour' : 'Sauvegarde chaque semaine',
                ]),
                'traductions' => json_encode([
                    'en' => ['nom' => $nom, 'fonctionnalites' => [
                        "{$sites} website{$s}",
                        "{$go} GB SSD storage",
                        $m ? "{$mails} business email addresses" : '1 business email address',
                        'SSL certificate included',
                        $quotidienne ? 'Daily backup' : 'Weekly backup',
                    ]],
                    'es' => ['nom' => $nom, 'fonctionnalites' => [
                        "{$sites} sitio{$s} web",
                        "{$go} GB de espacio SSD",
                        $m ? "{$mails} correos empresariales" : '1 correo empresarial',
                        'Certificado SSL incluido',
                        $quotidienne ? 'Copia de seguridad diaria' : 'Copia de seguridad semanal',
                    ]],
                ]),
                'mis_en_avant' => $nom === 'Business',
                'actif' => false,
                'ordre' => $i + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Un plan publié a pu être vendu : seuls les brouillons partent.
        DB::table('plans')->whereIn('slug', self::SLUGS)->where('actif', false)->delete();
    }
};
