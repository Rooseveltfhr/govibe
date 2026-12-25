<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les factures saisies dans l'ERP sont en gourdes, formulaire et PDF compris,
 * mais la colonne `devise`, ajoutée plus tard, leur a donné sa valeur par
 * défaut : USD. L'espace client affiche désormais cette devise.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('invoices')
            ->where('reference', 'like', 'INV-%')
            ->whereNull('abonnement_id')
            ->where('devise', 'USD')
            ->whereNotExists(fn ($q) => $q->from('commandes_domaine')->whereColumn('commandes_domaine.invoice_id', 'invoices.id'))
            ->update(['devise' => 'HTG']);
    }

    public function down(): void
    {
        // Remettre une devise fausse n'aiderait personne.
    }
};
