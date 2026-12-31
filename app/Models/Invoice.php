<?php

namespace App\Models;

use App\Paiement\PaiementConstate;
use App\Services\Factures\AlerteFacture;
use App\Services\Factures\ReglementFacture;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Invoice extends Model implements PaiementConstate
{
    use HasFactory;

    protected $fillable = [
        'reference',
        'client_id',
        'abonnement_id',
        'periode_debut',
        'periode_fin',
        'devise',
        'taux_change',
        'montant_converti',
        'devise_convertie',
        'project_id',
        'booking_id',
        'subtotal',
        'tax_rate',
        'tax_amount',
        'discount',
        'total',
        'status',
        'issued_date',
        'due_date',
        'paid_at',
        'payment_method',
        'paiement_id',
        'marque',
        'langue',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'discount' => 'decimal:2',
            'total' => 'decimal:2',
            'issued_date' => 'date',
            'due_date' => 'date',
            'paid_at' => 'datetime',
            'periode_debut' => 'date',
            'periode_fin' => 'date',
            'taux_change' => 'decimal:6',
            'montant_converti' => 'decimal:2',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function abonnement(): BelongsTo
    {
        return $this->belongsTo(Abonnement::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** Celui qui l'a soldée. */
    public function paiement(): BelongsTo
    {
        return $this->belongsTo(Paiement::class);
    }

    /** Toutes les tentatives, abouties ou non. */
    public function paiements(): MorphMany
    {
        return $this->morphMany(Paiement::class, 'payable');
    }

    /** @return array<string, string> */
    public static function statutsClient(): array
    {
        return ['sent' => 'À régler', 'paid' => 'Réglée', 'overdue' => 'En retard', 'cancelled' => 'Annulée'];
    }

    /**
     * De l'argent est peut-être déjà parti : une preuve attend un agent, ou la
     * passerelle n'a pas pu dire si un paiement récent est passé. Tant que c'est
     * vrai, on ne réclame rien, on ne suspend rien, on n'encaisse pas deux fois.
     */
    public function reglementEnCours(): bool
    {
        return $this->paiements()->whereIn('statut', ['verification', 'en_attente'])->get()->contains(
            fn (Paiement $p) => $p->statut === 'verification' || ($p->sansReponse() && $p->created_at->gt(now()->subDay()))
        );
    }

    public function estAPayer(): bool
    {
        return in_array($this->status, ['sent', 'overdue'], true) && (float) $this->total > 0;
    }

    /**
     * La conversion écrite sur la facture : c'est elle que le client règle,
     * même si le taux du jour a changé.
     *
     * @return array{devise: string, taux: float, montant: float}|null
     */
    public function getConversionGeleeAttribute(): ?array
    {
        return $this->devise_convertie && $this->montant_converti !== null
            ? ['devise' => $this->devise_convertie, 'taux' => (float) $this->taux_change, 'montant' => (float) $this->montant_converti]
            : null;
    }

    public function paiementReussi(Paiement $paiement): void
    {
        app(ReglementFacture::class)->constater($this, $paiement);
    }

    /** Un agent a refusé le règlement : la facture reste due, le client l'apprend. */
    public function paiementRejete(Paiement $paiement): void
    {
        if ($this->fresh()?->estAPayer()) {
            app(AlerteFacture::class)->refusee($this, $paiement);
        }
    }
}
