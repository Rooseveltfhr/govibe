<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un compte chez l'hébergeur : ce que le client reçoit pour son abonnement. */
class CompteHebergement extends Model
{
    use HasUuids;

    protected $table = 'comptes_hebergement';

    protected $fillable = [
        'uuid', 'serveur_id', 'commande_id', 'abonnement_id', 'identifiant', 'domaine', 'forfait', 'email',
        'mot_de_passe', 'jeton_acces', 'statut', 'motif', 'tentatives', 'prochaine_tentative_le', 'en_cours_depuis',
        'cree_le', 'suspendu_le', 'confirme', 'appele_le', 'a_relire', 'domaine_douteux', 'acces_le',
    ];

    protected $casts = [
        'mot_de_passe' => 'encrypted',
        'tentatives' => 'integer',
        'prochaine_tentative_le' => 'datetime',
        'en_cours_depuis' => 'datetime',
        'cree_le' => 'datetime',
        'suspendu_le' => 'datetime',
        'appele_le' => 'datetime',
        'acces_le' => 'datetime',
        'confirme' => 'boolean',
        'domaine_douteux' => 'boolean',
        'a_relire' => 'boolean',
    ];

    protected $hidden = ['mot_de_passe', 'jeton_acces'];

    protected $attributes = ['statut' => 'a_creer', 'tentatives' => 0];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function serveur(): BelongsTo
    {
        return $this->belongsTo(ServeurHebergement::class, 'serveur_id');
    }

    public function commande(): BelongsTo
    {
        return $this->belongsTo(CommandeAbonnement::class, 'commande_id');
    }

    public function abonnement(): BelongsTo
    {
        return $this->belongsTo(Abonnement::class);
    }

    /** @return array<string, string> */
    public static function statuts(): array
    {
        return [
            'a_creer' => 'En attente de création', 'en_cours' => 'Création en cours', 'a_verifier' => 'À vérifier',
            'actif' => 'Actif', 'suspendu' => 'Suspendu', 'annule' => 'Annulé',
        ];
    }

    public function getStatutLibelleAttribute(): string
    {
        return self::statuts()[$this->statut] ?? $this->statut;
    }

    public function scopeDu(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->whereNull('prochaine_tentative_le')->orWhere('prochaine_tentative_le', '<=', now()));
    }

    /** Ceux dont l'état sur le serveur ne suit plus l'abonnement, ou n'est pas connu. */
    public function scopeDesaccordes(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w
            ->where(fn ($a) => $a->where('a_relire', true)->whereNotNull('abonnement_id'))
            ->orWhere(fn ($a) => $a->where('statut', 'actif')->whereHas('abonnement', fn ($b) => $b->serviceFerme()))
            ->orWhere(fn ($a) => $a->where('statut', 'suspendu')->whereHas('abonnement', fn ($b) => $b->serviceOuvert())));
    }
}
