<?php

namespace App\Models;

use App\Domaines\Registraires\RegistrairePilote;
use App\Domaines\RegistreRegistraires;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Registraire extends Model
{
    protected $fillable = [
        'pilote', 'nom', 'environnement', 'identifiants', 'actif',
        'solde', 'solde_alerte', 'solde_verifie_le',
    ];

    protected $casts = [
        'identifiants' => 'encrypted:array',
        'actif' => 'boolean',
        'solde' => 'decimal:2',
        'solde_alerte' => 'decimal:2',
        'solde_verifie_le' => 'datetime',
    ];

    protected $hidden = ['identifiants'];

    public function tarifs(): HasMany
    {
        return $this->hasMany(TarifDomaine::class);
    }

    public function api(): RegistrairePilote
    {
        return app(RegistreRegistraires::class)->pour($this);
    }

    public function estManuel(): bool
    {
        $classe = app(RegistreRegistraires::class)->classes()[$this->pilote] ?? null;

        return $classe !== null && ! $classe::automatique();
    }

    public function estConfigure(): bool
    {
        if ($this->estManuel()) {
            return true;
        }

        $champs = app(RegistreRegistraires::class)->champsRequis($this->pilote);

        foreach (array_keys($champs) as $champ) {
            if (blank(($this->identifiants ?? [])[$champ] ?? null)) {
                return false;
            }
        }

        return $champs !== [];
    }

    public function vendAuPublic(): bool
    {
        return $this->actif
            && $this->estConfigure()
            && ($this->environnement === 'production' || config('domaines.vente_en_test'));
    }

    public function soldeBas(): bool
    {
        return $this->solde !== null && (float) $this->solde <= (float) $this->solde_alerte;
    }

    /** Aperçu masqué : de quoi reconnaître une clé sans jamais la relire. */
    public function apercu(string $champ): ?string
    {
        $valeur = ($this->identifiants ?? [])[$champ] ?? null;

        return blank($valeur) ? null : mb_substr($valeur, 0, 3).str_repeat('•', 8);
    }
}
