<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Journal : qui a fait quoi sur un domaine, et quand. Jamais modifié. */
class EvenementDomaine extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'evenements_domaine';

    protected $fillable = ['domaine_id', 'commande_domaine_id', 'type', 'source', 'user_id', 'donnees'];

    protected $casts = ['donnees' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param string $source systeme · agent · client */
    public static function noter(
        string $type,
        string $source,
        ?Domaine $domaine = null,
        ?CommandeDomaine $commande = null,
        array $donnees = [],
        ?int $userId = null,
    ): void {
        static::create([
            'domaine_id' => $domaine?->id ?? $commande?->domaine_id,
            'commande_domaine_id' => $commande?->id,
            'type' => $type,
            'source' => $source,
            'user_id' => $userId,
            'donnees' => $donnees ?: null,
        ]);
    }
}
