<?php

namespace Modules\Tagtoa\App\Models\Host;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Tagtoa\App\Support\Tenant;

/**
 * Carte de visite de l'hôte (Biztap) vue par TAGTOA : table `vcards`, colonnes `id`, `name`, `tenant_id`.
 *
 * Sert UNIQUEMENT quand la classe `App\Models\Vcard` n'existe pas (application autonome, tests) : TAGTOA ne dépend alors d'aucune
 * classe de l'hôte. Quand l'hôte la fournit, Host::vcardClass() la préfère — comportement strictement inchangé en production.
 *
 * LECTURE SEULE et CLOISONNÉ par construction :
 *  - aucune création / modification / suppression, ni par instance (événements) ni en masse (Builder qui refuse update/delete) ;
 *  - une portée automatique limite TOUTE lecture au commerce courant — et ne renvoie RIEN s'il n'y en a pas (jamais « tout »).
 */
class HostVcard extends Model
{
    protected $table = 'vcards';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::addGlobalScope('tagtoa_host_commerce', function (Builder $q) {
            $commerce = Tenant::id();
            $commerce === null
                ? $q->whereRaw('1 = 0')
                : $q->where($q->getModel()->getTable().'.tenant_id', $commerce);
        });

        foreach (['creating', 'updating', 'deleting'] as $event) {
            static::$event(fn () => false);
        }
    }

    public function newEloquentBuilder($query): Builder
    {
        return new class($query) extends Builder {
            public function update(array $values)
            {
                throw new \LogicException('Les cartes de visite de l\'hôte sont en lecture seule pour TAGTOA.');
            }

            public function delete()
            {
                throw new \LogicException('Les cartes de visite de l\'hôte sont en lecture seule pour TAGTOA.');
            }

            public function forceDelete()
            {
                throw new \LogicException('Les cartes de visite de l\'hôte sont en lecture seule pour TAGTOA.');
            }

            public function increment($column, $amount = 1, array $extra = [])
            {
                throw new \LogicException('Les cartes de visite de l\'hôte sont en lecture seule pour TAGTOA.');
            }

            public function decrement($column, $amount = 1, array $extra = [])
            {
                throw new \LogicException('Les cartes de visite de l\'hôte sont en lecture seule pour TAGTOA.');
            }
        };
    }
}
