<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TAGTOA HÔTEL (HC-2) — le numéro WhatsApp de la réception, en OPTION.
 *
 * Stocké en chiffres seuls, indicatif du pays compris (« 50937123456 », jamais « +509 3712-3456 ») : c'est la forme
 * exacte que demande le lien `wa.me`. Aucun appel à WhatsApp, aucun jeton, aucune intégration : un lien que le téléphone
 * de l'invité ouvre dans SON application. Rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tagtoa_hotel_profiles') && ! Schema::hasColumn('tagtoa_hotel_profiles', 'reception_whatsapp')) {
            Schema::table('tagtoa_hotel_profiles', function (Blueprint $table) {
                $table->string('reception_whatsapp', 15)->nullable()->after('reception_email');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tagtoa_hotel_profiles', 'reception_whatsapp')) {
            Schema::table('tagtoa_hotel_profiles', function (Blueprint $table) {
                $table->dropColumn('reception_whatsapp');
            });
        }
    }
};
