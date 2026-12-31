<?php

namespace App\Models;

use App\Paiement\PaiementConstate;
use App\Services\Domaines\CommandesDomaine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Un achat à exécuter chez le registraire : enregistrement, renouvellement ou transfert. */
class CommandeDomaine extends Model implements PaiementConstate
{
    use HasUuids;

    protected $table = 'commandes_domaine';

    protected $guarded = ['id'];

    protected $hidden = ['titulaire', 'code_transfert'];

    protected $casts = [
        'annees' => 'integer',
        'prix_ht' => 'decimal:2',
        'tca_taux' => 'decimal:2',
        'montant_ttc' => 'decimal:2',
        'taux_change' => 'decimal:6',
        'montant_a_payer' => 'decimal:2',
        'cout_reel' => 'decimal:2',
        'titulaire' => 'encrypted:array',
        'code_transfert' => 'encrypted',
        'tentatives' => 'integer',
        'appel_lance_le' => 'datetime',
        'en_cours_depuis' => 'datetime',
        'prochaine_tentative_le' => 'datetime',
        'expiration_avant' => 'datetime',
        'traitee_le' => 'datetime',
    ];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function domaine(): BelongsTo
    {
        return $this->belongsTo(Domaine::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function registraire(): BelongsTo
    {
        return $this->belongsTo(Registraire::class);
    }

    public function passerelle(): BelongsTo
    {
        return $this->belongsTo(PasserellePaiement::class, 'passerelle_id');
    }

    public function paiement(): BelongsTo
    {
        return $this->belongsTo(Paiement::class);
    }

    public function preuve(): BelongsTo
    {
        return $this->belongsTo(PreuvePaiement::class, 'preuve_paiement_id');
    }

    public function facture(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function evenements(): HasMany
    {
        return $this->hasMany(EvenementDomaine::class)->latest('created_at');
    }

    public static function genererReference(): string
    {
        do {
            $reference = 'ND-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));
        } while (static::where('reference', $reference)->exists());

        return $reference;
    }

    public static function types(): array
    {
        return [
            'enregistrement' => 'Enregistrement',
            'renouvellement' => 'Renouvellement',
            'transfert' => 'Transfert',
        ];
    }

    public static function statuts(): array
    {
        return [
            'paiement_attente' => 'Paiement en attente',
            'payee' => 'Payée, en file',
            'en_cours' => 'En cours chez le registraire',
            'transfert_en_cours' => 'Transfert en cours',
            'livree' => 'Livrée',
            'a_verifier' => 'À vérifier par l\'équipe',
            'annulee' => 'Annulée',
        ];
    }

    public function getTypeLibelleAttribute(): string
    {
        return self::types()[$this->type] ?? $this->type;
    }

    public function getStatutLibelleAttribute(): string
    {
        return self::statuts()[$this->statut] ?? $this->statut;
    }

    /** Ce que le client lit : il n'a pas à connaître nos incidents internes. */
    public function getStatutClientAttribute(): string
    {
        return match ($this->statut) {
            'payee', 'en_cours', 'a_verifier' => 'En cours de traitement',
            default => $this->statut_libelle,
        };
    }

    public function getMontantAfficheAttribute(): string
    {
        return number_format((float) $this->montant_a_payer, 2, ',', ' ').' '.$this->devise_paiement;
    }

    /** Commandes réglées dont l'issue n'est pas encore connue. */
    public function scopeEngagees(Builder $q): Builder
    {
        return $q->whereIn('statut', ['payee', 'en_cours', 'transfert_en_cours', 'a_verifier']);
    }

    /**
     * Commandes qui réservent le nom : engagées, ou réglées à la main avec une
     * preuve et un paiement qu'aucun agent n'a encore refusés.
     */
    public function scopeReservantes(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w
            ->whereIn('statut', ['payee', 'en_cours', 'transfert_en_cours', 'a_verifier'])
            ->orWhere(fn ($p) => $p->where('statut', 'paiement_attente')
                ->whereHas('preuve', fn ($pr) => $pr->where('statut', '!=', 'rejetee'))
                ->whereHas('paiement', fn ($pa) => $pa->whereIn('statut', ['initie', 'en_attente', 'verification']))));
    }

    public function paiementReussi(Paiement $paiement): void
    {
        app(CommandesDomaine::class)->constaterPaiement($this);
    }

    /** Un agent a refusé le règlement : la commande se ferme et libère le nom. */
    public function paiementRejete(Paiement $paiement): void
    {
        if ($this->fresh()?->statut === 'paiement_attente') {
            app(CommandesDomaine::class)->annuler($this, 'Paiement refusé : '.$paiement->echec_motif);
        }
    }
}
