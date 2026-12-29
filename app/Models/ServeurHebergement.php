<?php

namespace App\Models;

use App\Hebergement\PiloteServeur;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServeurHebergement extends Model
{
    protected $table = 'serveurs_hebergement';

    protected $fillable = ['pilote', 'nom', 'hote', 'port', 'utilisateur', 'cle', 'ip', 'ns1', 'ns2', 'capacite', 'actif', 'teste_le'];

    protected $casts = [
        'cle' => 'encrypted',
        'port' => 'integer',
        'capacite' => 'integer',
        'actif' => 'boolean',
        'teste_le' => 'datetime',
    ];

    protected $hidden = ['cle'];

    protected $attributes = ['pilote' => 'directadmin', 'port' => 2222, 'actif' => false];

    public function comptes(): HasMany
    {
        return $this->hasMany(CompteHebergement::class, 'serveur_id');
    }

    public function api(): PiloteServeur
    {
        $classe = config("hebergement.pilotes.{$this->pilote}")
            ?? throw new \LogicException("Aucun pilote pour le serveur « {$this->pilote} ».");

        return new $classe($this);
    }

    /** Le premier serveur ouvert qui a encore de la place. */
    public static function disponible(): ?self
    {
        return self::where('actif', true)->whereNotNull('cle')
            ->withCount(['comptes' => fn ($q) => $q->where('statut', '!=', 'annule')])->orderBy('id')->get()
            ->first(fn (self $s) => $s->capacite === null || $s->comptes_count < $s->capacite);
    }
}
