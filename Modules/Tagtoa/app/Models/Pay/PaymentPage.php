<?php

namespace Modules\Tagtoa\App\Models\Pay;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Modules\Tagtoa\App\Support\BelongsToTenant;

/**
 * TAGTOA Pay — page de paiement publique (tagtoa.com/pay/{alias}).
 */
class PaymentPage extends Model
{
    use BelongsToTenant;

    protected $table = 'tagtoa_payment_pages';

    /** Un lien facture un client, ou reçoit un don. */
    public const TYPE_INVOICE  = 'invoice';
    public const TYPE_DONATION = 'donation';

    public const TYPES = [
        self::TYPE_INVOICE  => 'Facture / paiement',
        self::TYPE_DONATION => 'Don / soutien',
    ];

    protected $fillable = [
        'vcard_id', 'tenant_id', 'title', 'type', 'alias', 'description',
        'default_currency', 'amount', 'is_active', 'is_library', 'views',
    ];

    protected $casts = ['is_active' => 'boolean',
        'is_library' => 'boolean', 'views' => 'integer', 'amount' => 'decimal:2'];

    /** Prix fixe imposé ? (montant renseigné et > 0). */
    public function hasFixedAmount(): bool
    {
        return $this->amount !== null && (float) $this->amount > 0;
    }

    /** Méthodes supportées : label + icône (classe FA complète) + région (groupe UI). */
    public const METHODS = [
        // Haïti — mobile money
        'moncash'     => ['label' => 'MonCash',                  'icon' => 'fa-solid fa-mobile-screen-button', 'region' => 'haiti'],
        'natcash'     => ['label' => 'NatCash',                  'icon' => 'fa-solid fa-mobile-screen-button', 'region' => 'haiti'],
        'lajancash'   => ['label' => 'LajanCash',               'icon' => 'fa-solid fa-mobile-screen-button', 'region' => 'haiti'],
        // Haïti — virements bancaires
        'unibank'     => ['label' => 'Virement Unibank',        'icon' => 'fa-solid fa-building-columns',      'region' => 'haiti'],
        'sogebank'    => ['label' => 'Virement Sogebank',       'icon' => 'fa-solid fa-building-columns',      'region' => 'haiti'],
        'bnc'         => ['label' => 'Virement BNC',            'icon' => 'fa-solid fa-building-columns',      'region' => 'haiti'],
        'capitalbank' => ['label' => 'Virement Capital Bank',   'icon' => 'fa-solid fa-building-columns',      'region' => 'haiti'],
        'buh'         => ['label' => 'Virement BUH',            'icon' => 'fa-solid fa-building-columns',      'region' => 'haiti'],
        // Cash
        'cash'        => ['label' => 'Cash',                     'icon' => 'fa-solid fa-money-bill-wave',       'region' => 'local'],
        'cod'         => ['label' => 'Cash on Delivery',        'icon' => 'fa-solid fa-box-open',              'region' => 'local'],
        // Diaspora / international
        'zelle'       => ['label' => 'Zelle',                    'icon' => 'fa-solid fa-dollar-sign',           'region' => 'diaspora'],
        'cashapp'     => ['label' => 'Cash App',                'icon' => 'fa-solid fa-dollar-sign',           'region' => 'diaspora'],
        'venmo'       => ['label' => 'Venmo',                    'icon' => 'fa-solid fa-dollar-sign',           'region' => 'diaspora'],
        'paypal'      => ['label' => 'PayPal',                   'icon' => 'fa-brands fa-paypal',               'region' => 'intl'],
        'card'        => ['label' => 'Carte (VISA/Mastercard)', 'icon' => 'fa-solid fa-credit-card',           'region' => 'intl'],
        'bank_intl'   => ['label' => 'Virement international',   'icon' => 'fa-solid fa-building-columns',       'region' => 'intl'],
        'wise'        => ['label' => 'Wise',                     'icon' => 'fa-solid fa-money-bill-transfer',   'region' => 'intl'],
        // Crypto
        'usdt'        => ['label' => 'USDT (Tether)',           'icon' => 'fa-solid fa-dollar-sign',           'region' => 'crypto'],
        'usdc'        => ['label' => 'USDC',                     'icon' => 'fa-solid fa-dollar-sign',           'region' => 'crypto'],
        'btc'         => ['label' => 'Bitcoin (BTC)',          'icon' => 'fa-brands fa-bitcoin',              'region' => 'crypto'],
        'eth'         => ['label' => 'Ethereum (ETH)',         'icon' => 'fa-brands fa-ethereum',             'region' => 'crypto'],
        'binance'     => ['label' => 'Binance Pay',            'icon' => 'fa-solid fa-coins',                 'region' => 'crypto'],
        'crypto'      => ['label' => 'Autre crypto',           'icon' => 'fa-solid fa-coins',                 'region' => 'crypto'],
        // TAGTOA
        'tagtoa_card' => ['label' => 'Carte TAGTOA',           'icon' => 'fa-solid fa-id-card',               'region' => 'tagtoa'],
    ];

    /**
     * Alias qu'une page ne peut pas porter : ils sont déjà une route fixe sous
     * /pay/. « result » est la page où atterrit tout client après un paiement
     * en ligne — une page de ce nom serait soit injoignable (la route fixe
     * passe avant), soit, si l'ordre des routes changeait un jour, la page que
     * voient TOUS les clients de TOUS les marchands après avoir payé.
     */
    public const RESERVED_ALIASES = ['result'];

    /**
     * Les pages qu'un client peut réellement ouvrir sur /pay/{alias}.
     *
     * PublicController::show() refuse (404) une page inactive et la page
     * technique « Moyens de paiement » (`is_library`). Tout lien « Payer »
     * posé ailleurs (menu, boutique, réservation, événement, liens) doit donc
     * pointer vers une page de ce périmètre, jamais vers l'autre : sinon le
     * client qui vient de commander clique « Payer » et tombe sur une 404.
     */
    public function scopeServable($query)
    {
        return $query->where('is_active', true)->where('is_library', false);
    }

    public static function generateAlias(string $base): string
    {
        $slug = Str::slug($base) ?: 'pay';
        $alias = $slug; $i = 1;
        while (in_array($alias, self::RESERVED_ALIASES, true) || static::query()->where('alias', $alias)->exists()) {
            $alias = $slug.'-'.(++$i);
        }
        return $alias;
    }

    public function vcard(): BelongsTo
    {
        return $this->belongsTo(\Modules\Tagtoa\App\Support\Host::vcardClass(), 'vcard_id');
    }

    /**
     * Méthodes portées par CETTE page. Depuis le passage des moyens au niveau
     * marchand, seule la page « bibliothèque » en porte : pour afficher ce que
     * verra un client, passer par MerchantMethods, jamais par cette relation.
     */
    public function methods(): HasMany
    {
        return $this->hasMany(PaymentMethod::class, 'payment_page_id')->orderBy('sort');
    }

    public function proofs(): HasMany
    {
        return $this->hasMany(PaymentProof::class, 'payment_page_id')->latest();
    }

    public function getPublicUrlAttribute(): string
    {
        return url('/pay/'.$this->alias);
    }
}
