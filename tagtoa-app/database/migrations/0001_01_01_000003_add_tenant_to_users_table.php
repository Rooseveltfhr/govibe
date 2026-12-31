<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compte TAGTOA : identifiant de cloisonnement (tenant_id), téléphone, actif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('tenant_id', 36)->nullable()->unique()->after('id');
            $table->string('phone', 40)->nullable()->after('email');
            $table->boolean('is_active')->default(true)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['tenant_id']);
            $table->dropColumn(['tenant_id', 'phone', 'is_active']);
        });
    }
};
