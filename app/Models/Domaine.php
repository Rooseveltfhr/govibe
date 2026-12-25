<?php

namespace App\Models;

use App\Domaines\Registraires\InfoDomaine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un domaine réellement enregistré, au nom d'un client. */
class Domaine extends Model
{
    use HasUuids;

    protected $fillable = [
        'uuid', 'nom', 'extension', 'client_id', 'registraire_id', 'environnement',
        'statut', 'expire_le', 'serveurs', 'verrouille', 'dernier_rappel', 'synchronise_le', 'absences',
    ];

    protected $casts = [
        'expire_le' => 'datetime',
        'serveurs' => 'array',
        'verrouille' => 'boolean',
        'dernier_rappel' => 'integer',
        'synchronise_le' => 'datetime',
    ];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function registraire(): BelongsTo
    {
        return $this->belongsTo(Registraire::class);
    }

    public function commandes(): HasMany
    {
        return $this->hasMany(CommandeDomaine::class)->latest();
    }

    public function evenements(): HasMany
    {
        return $this->hasMany(EvenementDomaine::class)->latest('created_at');
    }

    /** « sorti » : parti chez un autre registraire, ou perdu après expiration. */
    public function scopeGeres(Builder $q): Builder
    {
        return $q->where('statut', 'actif');
    }

    /**
     * Domaines qui empêchent une commande passée dans ce mode. Un domaine de
     * test n'existe pas : il ne bloque jamais une vraie vente.
     */
    public function scopeOccupant(Builder $q, string $environnement): Builder
    {
        return $q->where('statut', 'actif')->whereIn('environnement', ['production', $environnement]);
    }

    public function estExpire(): bool
    {
        return $this->expire_le !== null && $this->expire_le->isPast();
    }

    public function joursRestants(): ?int
    {
        return $this->expire_le === null
            ? null
            : (int) floor(now()->diffInDays($this->expire_le, false));
    }

    public function getStatutLibelleAttribute(): string
    {
        return match (true) {
            $this->statut === 'sorti' => 'N\'est plus chez GOVIBE',
            $this->estExpire() => 'Expiré',
            $this->joursRestants() !== null && $this->joursRestants() <= 30 => 'À renouveler',
            default => 'Actif',
        };
    }

    public function appliquer(InfoDomaine $info): void
    {
        // Une nouvelle échéance rouvre le cycle des rappels.
        if ($info->expireLe && ! $info->expireLe->equalTo($this->expire_le ?? now()->subCentury())) {
            $this->dernier_rappel = null;
        }

        $this->fill([
            'expire_le' => $info->expireLe ?? $this->expire_le,
            'serveurs' => $info->serveurs,
            'verrouille' => $info->verrouille,
            'synchronise_le' => now(),
            'absences' => 0,
        ])->save();
    }

    /** Une clé de registraire passée en production ne pilote pas un domaine de test. */
    public function pilotable(): bool
    {
        return ! $this->registraire->estManuel() && $this->renouvelable();
    }

    /** Vrai aussi pour un registre manuel : l'équipe fait alors le renouvellement. */
    public function renouvelable(): bool
    {
        return $this->statut === 'actif'
            && $this->registraire->estConfigure()
            && $this->registraire->environnement === $this->environnement;
    }
}
