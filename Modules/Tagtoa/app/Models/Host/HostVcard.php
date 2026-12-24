<?php

namespace Modules\Tagtoa\App\Models\Host;

use Illuminate\Database\Eloquent\Model;

/**
 * Carte de visite de l'hôte (Biztap) vue par TAGTOA : table `vcards`, colonnes `id`, `name`, `tenant_id`.
 *
 * Sert UNIQUEMENT quand la classe `App\Models\Vcard` n'existe pas (application autonome, tests) : TAGTOA ne dépend alors d'aucune
 * classe de l'hôte. Quand l'hôte la fournit, Host::vcardClass() la préfère — comportement strictement inchangé en production.
 * Lecture seule par construction : TAGTOA ne crée ni ne modifie jamais une carte de l'hôte.
 */
class HostVcard extends Model
{
    protected $table = 'vcards';

    public $timestamps = false;

    protected $guarded = ['*'];

    public static function booted(): void
    {
        foreach (['creating', 'updating', 'deleting'] as $event) {
            static::$event(fn () => false);
        }
    }
}
