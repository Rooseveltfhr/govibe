<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TAGTOA HÔTEL (HC-1) — la conversation entre un invité et la réception.
 *
 * - `tagtoa_hotel_threads` : une conversation par séjour d'invité. L'invité n'a pas de compte :
 *   `reference` (publique, courte, UNIQUE) + secret de 128 bits dont SEULE l'empreinte est stockée.
 *   La conversation est indépendante du support (QR/NFC) : remplacer le support ne coupe rien, et
 *   l'invité suivant d'une chambre ne voit jamais celle du précédent (nouveau secret à chaque départ).
 * - Pas de jointure pour savoir « qui a lu quoi » : quatre curseurs sur la conversation
 *   (`last_guest_msg_id`, `last_staff_msg_id`, `staff_seen_id`, `guest_seen_id`) suffisent à compter les
 *   non-lus et à afficher « lu », avec une seule lecture indexée.
 * - `tagtoa_hotel_messages.client_uuid` : généré par l'appareil de l'invité AVANT l'envoi. Un message
 *   écrit hors ligne puis renvoyé dix fois n'existe qu'une fois (unique par conversation).
 *
 * Rejouable : ne fait rien si les tables existent déjà. Index nommés courts (limite MySQL de 64).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tagtoa_hotel_threads')) {
            Schema::create('tagtoa_hotel_threads', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id', 64);
                $table->unsignedBigInteger('room_id');
                $table->string('reference', 16)->unique('hotel_threads_ref_uq');
                $table->char('secret_hash', 64);
                $table->string('status', 12)->default('open');
                $table->unsignedBigInteger('last_guest_msg_id')->default(0);
                $table->unsignedBigInteger('last_staff_msg_id')->default(0);
                $table->unsignedBigInteger('staff_seen_id')->default(0);
                $table->unsignedBigInteger('guest_seen_id')->default(0);
                $table->unsignedInteger('guest_msg_count')->default(0);
                $table->timestamp('last_message_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->unsignedBigInteger('closed_by_staff_id')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'status', 'last_message_at'], 'hotel_threads_tenant_status_idx');
                $table->index(['room_id', 'status'], 'hotel_threads_room_status_idx');
            });
        }

        if (! Schema::hasTable('tagtoa_hotel_messages')) {
            Schema::create('tagtoa_hotel_messages', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id', 64);
                $table->unsignedBigInteger('thread_id');
                $table->string('sender', 5);                       // guest | staff
                $table->unsignedBigInteger('staff_id')->nullable();
                $table->string('body', 500);
                $table->char('client_uuid', 36)->nullable();
                $table->timestamps();

                $table->unique(['thread_id', 'client_uuid'], 'hotel_msgs_thread_uuid_uq');
                $table->index(['thread_id', 'id'], 'hotel_msgs_thread_id_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tagtoa_hotel_messages');
        Schema::dropIfExists('tagtoa_hotel_threads');
    }
};
