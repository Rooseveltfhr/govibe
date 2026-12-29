<?php

namespace Modules\Tagtoa\App\Console;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Tagtoa\App\Models\Hotel\HotelRequest;
use Modules\Tagtoa\App\Support\Hotel\HotelRequestRules as R;

/**
 * php artisan tagtoa:hotel:purge-requests [--days=90]
 *
 * Rétention des demandes d'invités (H5) : le texte libre (précision de l'invité, motif de refus) est
 * EFFACÉ pour les demandes closes depuis plus de N jours, et pour toute demande vieille de plus de
 * 2×N jours même restée ouverte. La ligne (service, statut, dates) reste pour les statistiques ;
 * seul ce qu'un invité a pu écrire disparaît. Les messages de la messagerie (HC-1) suivent leur propre délai (30 jours).
 * Rejouable sans effet.
 */
class PurgeHotelRequestsCommand extends Command
{
    protected $signature = 'tagtoa:hotel:purge-requests {--days= : Délai en jours (défaut 90)}';

    protected $description = 'Efface le texte libre des vieilles demandes d\'invités (hôtel).';

    public static function schedule(Schedule $schedule): void
    {
        $schedule->command('tagtoa:hotel:purge-requests')->dailyAt('03:17')->withoutOverlapping(60);
    }

    public function handle(): int
    {
        $jours = max(1, (int) ($this->option('days') ?: R::PURGE_DAYS));
        $seuil = now()->subDays($jours);
        $seuilOuvertes = now()->subDays($jours * 2);

        $n = HotelRequest::allTenants()
            ->where(fn ($q) => $q->whereNotNull('note')->orWhereNotNull('reason'))
            ->where(function ($q) use ($seuil, $seuilOuvertes) {
                $q->where(fn ($c) => $c->whereNotIn('status', R::OPEN)->where('updated_at', '<', $seuil))
                  ->orWhere('created_at', '<', $seuilOuvertes);
            })
            ->update(['note' => null, 'reason' => null]);

        $this->info("Demandes d'invités : texte libre effacé sur $n ligne(s).");

        // Commandes de chambre (room service) : nom, téléphone et note de l'invité effacés après le même délai, une
        // fois la commande terminée. La ligne reste (montants, articles, statut) pour la comptabilité.
        $ids = \Modules\Tagtoa\App\Models\Menu\Order::allTenants()->whereNotNull('hotel_room_id')
            ->where(function ($q) use ($seuil, $seuilOuvertes) {
                // Terminées : après le délai. Restées ouvertes : après le double (même règle que les demandes).
                $q->where(fn ($c) => $c->whereIn('status', \Modules\Tagtoa\App\Models\Menu\Order::DONE_STATUSES)->where('updated_at', '<', $seuil))
                  ->orWhere('placed_at', '<', $seuilOuvertes);
            })
            ->where(fn ($q) => $q->whereNotNull('customer_name')->orWhereNotNull('customer_phone')->orWhereNotNull('note'))
            ->pluck('id');
        $o = 0;
        foreach ($ids->chunk(500) as $lot) {
            $o += \Modules\Tagtoa\App\Models\Menu\Order::allTenants()->whereIn('id', $lot)
                ->update(['customer_name' => null, 'customer_phone' => null, 'note' => null]);
            // Copie dans la colonne vertébrale (tagtoa_orders) : le même nom/téléphone y vit aussi.
            \Modules\Tagtoa\App\Models\Order\Order::allTenants()->where('source_type', 'menu_order')->whereIn('source_id', $lot)
                ->update(['customer_name' => null, 'customer_phone' => null]);
        }
        // Réservations (HM-3) : nom, téléphone et précision effacés — refusées/annulées après le délai, confirmées une fois le
        // séjour passé depuis le délai, restées « nouvelles » au-delà du double. La ligne, le prix et le total restent.
        $rez = \Modules\Tagtoa\App\Models\Hotel\HotelReservation::allTenants()
            ->where(function ($q) use ($seuil, $seuilOuvertes) {
                $q->where(fn ($c) => $c->whereIn('status', ['refused', 'cancelled'])->where('updated_at', '<', $seuil))
                  ->orWhere(fn ($c) => $c->where('status', 'confirmed')->whereDate('starts_on', '<', $seuil->toDateString()))
                  ->orWhere(fn ($c) => $c->where('status', 'new')->where('created_at', '<', $seuilOuvertes));
            })
            ->where(fn ($q) => $q->whereNotNull('guest_name')->orWhereNotNull('guest_phone')->orWhereNotNull('note')->orWhereNotNull('phone_key')->orWhereNotNull('reason'))
            ->update(['guest_name' => null, 'guest_phone' => null, 'phone_key' => null, 'note' => null, 'reason' => null]);
        $this->info("Réservations : données de l'invité effacées sur $rez ligne(s).");

        $this->info("Commandes de chambre : données de l'invité effacées sur $o ligne(s).");

        // Messagerie (HC-1) : les messages des conversations inactives depuis HotelChatRules::PURGE_DAYS (30 jours) sont effacés.
        // Délai propre à la messagerie (plus court que les demandes : on y écrit plus librement) ; la conversation reste, vidée.
        $m = app(\Modules\Tagtoa\App\Services\Hotel\HotelChatService::class)->purge();
        $this->info("Messagerie : $m message(s) d'invité effacé(s).");

        return self::SUCCESS;
    }
}
