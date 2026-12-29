<?php

namespace Modules\Tagtoa\App\Models\Hotel;

use Illuminate\Database\Eloquent\Model;
use Modules\Tagtoa\App\Support\BelongsToTenant;

/**
 * TAGTOA HÔTEL (HC-1) — une conversation invité ↔ réception. Isolée par commerce.
 * `secret_hash` ne sort jamais en JSON.
 */
class HotelThread extends Model
{
    use BelongsToTenant;

    protected $table = 'tagtoa_hotel_threads';

    protected $fillable = [
        'tenant_id', 'room_id', 'reference', 'secret_hash', 'status', 'last_guest_msg_id', 'last_staff_msg_id',
        'staff_seen_id', 'guest_seen_id', 'guest_msg_count', 'last_message_at', 'closed_at', 'closed_by_staff_id',
    ];

    protected $hidden = ['secret_hash'];

    protected $casts = ['last_message_at' => 'datetime', 'closed_at' => 'datetime'];

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /** Un message de l'invité attend une réponse de la réception. */
    public function hasUnreadForStaff(): bool
    {
        return $this->isOpen() && $this->last_guest_msg_id > $this->staff_seen_id;
    }
}
