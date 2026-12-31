<?php

namespace Modules\Tagtoa\App\Models\Hotel;

use Illuminate\Database\Eloquent\Model;
use Modules\Tagtoa\App\Support\BelongsToTenant;

/**
 * TAGTOA HÔTEL (HC-1) — un message d'une conversation. Isolé par commerce.
 * `staff_id` n'est jamais montré à l'invité : il voit « Réception », jamais une personne.
 */
class HotelMessage extends Model
{
    use BelongsToTenant;

    protected $table = 'tagtoa_hotel_messages';

    protected $fillable = ['tenant_id', 'thread_id', 'sender', 'staff_id', 'body', 'client_uuid'];

    protected $hidden = ['staff_id'];
}
