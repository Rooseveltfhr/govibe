<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Le prix de vente d'une extension, pour douze mois. */
class TarifDomaine extends Model
{
    protected $table = 'tarifs_domaine';

    protected $fillable = [
        'extension', 'registraire_id',
        'prix_enregistrement', 'prix_renouvellement', 'prix_transfert', 'devise', 'tca_taux',
        'cout_enregistrement', 'cout_renouvellement', 'cout_transfert', 'couts_verifies_le',
        'frais_enregistrement', 'frais_renouvellement', 'frais_transfert',
        'actif', 'ordre',
    ];

    protected $casts = [
        'prix_enregistrement' => 'decimal:2',
        'prix_renouvellement' => 'decimal:2',
        'prix_transfert' => 'decimal:2',
        'tca_taux' => 'decimal:2',
        'cout_enregistrement' => 'decimal:2',
        'cout_renouvellement' => 'decimal:2',
        'cout_transfert' => 'decimal:2',
        'frais_enregistrement' => 'decimal:2',
        'frais_renouvellement' => 'decimal:2',
        'frais_transfert' => 'decimal:2',
        'couts_verifies_le' => 'datetime',
        'actif' => 'boolean',
        'ordre' => 'integer',
    ];

    protected static function booted(): void
    {
        // À chaque enregistrement, donc aussi quand le fournisseur change ses
        // coûts : la marge voulue par l'équipe reste la même.
        static::saving(fn (self $t) => $t->calculerPrix());
    }

    /** Prix = coût du fournisseur + frais de GOVIBE, quand des frais sont fixés. */
    public function calculerPrix(): void
    {
        foreach (['enregistrement', 'renouvellement', 'transfert'] as $type) {
            $frais = $this->getAttribute('frais_'.$type);

            if ($frais !== null && $this->cout($type) !== null) {
                $this->setAttribute('prix_'.$type, round($this->cout($type) + (float) $frais, 2));
            }
        }
    }

    public function registraire(): BelongsTo
    {
        return $this->belongsTo(Registraire::class);
    }

    public function prix(string $type): ?float
    {
        $prix = $this->getAttribute('prix_'.$type);

        return $prix === null ? null : (float) $prix;
    }

    public function cout(string $type): ?float
    {
        $cout = $this->getAttribute('cout_'.$type);

        return $cout === null ? null : (float) $cout;
    }

    public function marge(string $type): ?float
    {
        return $this->prix($type) === null || $this->cout($type) === null
            ? null
            : round($this->prix($type) - $this->cout($type), 2);
    }

    /**
     * Pourquoi l'extension n'est pas en vente, ou null si elle l'est.
     *
     * Le renouvellement compte autant que l'achat : vendre une première année
     * rentable et perdre de l'argent chaque année suivante se découvre trop tard.
     */
    public function obstacle(): ?string
    {
        return match (true) {
            $this->prix('enregistrement') === null || $this->prix('renouvellement') === null => 'Prix de vente incomplet.',
            $this->prix('enregistrement') <= 0 || $this->prix('renouvellement') <= 0 => 'Le prix de vente doit dépasser zéro.',
            $this->cout('enregistrement') === null || $this->cout('renouvellement') === null => $this->registraire->estManuel()
                ? 'Coût à saisir.' : 'Coût pas encore relu chez le registraire.',
            $this->marge('enregistrement') < 0 => 'L\'enregistrement est vendu à perte.',
            $this->marge('renouvellement') < 0 => 'Le renouvellement est vendu à perte.',
            default => null,
        };
    }

    public function transfertPossible(): bool
    {
        return $this->prix('transfert') > 0 && $this->marge('transfert') !== null && $this->marge('transfert') >= 0;
    }

    /** Ce que le visiteur peut réellement acheter en ce moment. */
    public static function enVente(): Collection
    {
        return static::with('registraire')->where('actif', true)
            ->orderBy('ordre')->orderBy('extension')->get()
            ->filter(fn (self $t) => $t->obstacle() === null && $t->registraire->vendAuPublic())
            ->values();
    }

    /** @return array{ht: float, taxe: float, ttc: float} */
    public function montants(string $type): array
    {
        $ht = (float) $this->prix($type);
        $taxe = round($ht * (float) $this->tca_taux / 100, 2);

        return ['ht' => $ht, 'taxe' => $taxe, 'ttc' => round($ht + $taxe, 2)];
    }
}
