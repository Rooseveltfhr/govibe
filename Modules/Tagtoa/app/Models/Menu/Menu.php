<?php

namespace Modules\Tagtoa\App\Models\Menu;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Tagtoa\App\Models\Pay\PaymentPage;
use Modules\Tagtoa\App\Support\BelongsToTenant;
use Modules\Tagtoa\App\Support\Menu\BusinessHours;
use Modules\Tagtoa\App\Support\Menu\Translatable;

/**
 * TAGTOA MENU — menu digital d'un établissement (tagtoa.com/menu/{alias}).
 * Restaurants, clubs, lounges, hôtels, bars, cafés : vente de produits & services
 * via NFC/QR, avec commande WhatsApp et lien de paiement TAGTOA Pay optionnel.
 */
class Menu extends Model
{
    use BelongsToTenant;

    protected $table = 'tagtoa_menus';

    /**
     * Types d'établissement : label + icône FA + description courte.
     *
     * `desc` n'est lu que par la grille de cartes de l'assistant (voir
     * menu/_form-body.blade.php) — le <select> classique n'affiche que le
     * label, comme avant. Clé purement additive : aucun des autres lecteurs
     * de TYPES (POS, Business…) n'y touche.
     */
    public const TYPES = [
        'restaurant' => ['label' => 'Restaurant', 'icon' => 'fa-solid fa-utensils', 'desc' => 'Menu, tables, commandes'],
        'cafe'       => ['label' => 'Café',        'icon' => 'fa-solid fa-mug-hot', 'desc' => 'Boissons, snacks'],
        'bar'        => ['label' => 'Bar',         'icon' => 'fa-solid fa-martini-glass', 'desc' => 'Boissons, cocktails'],
        'club'       => ['label' => 'Club',        'icon' => 'fa-solid fa-record-vinyl', 'desc' => 'Soirées, bouteilles, VIP'],
        'lounge'     => ['label' => 'Lounge',      'icon' => 'fa-solid fa-couch', 'desc' => 'Cocktails, chicha, ambiance'],
        'hotel'      => ['label' => 'Hôtel',       'icon' => 'fa-solid fa-hotel', 'desc' => 'Chambres, services'],
        'pharmacy'   => ['label' => 'Pharmacie',   'icon' => 'fa-solid fa-prescription-bottle-medical', 'desc' => 'Médicaments, parapharmacie'],
        'clinic'     => ['label' => 'Clinique',    'icon' => 'fa-solid fa-stethoscope', 'desc' => 'Consultations, soins'],
        'boutique'   => ['label' => 'Boutique / Magasin', 'icon' => 'fa-solid fa-bag-shopping', 'desc' => 'Articles, vêtements, accessoires'],
        'quincaillerie' => ['label' => 'Quincaillerie', 'icon' => 'fa-solid fa-screwdriver-wrench', 'desc' => 'Outils, matériaux, plomberie'],
        'salon'      => ['label' => 'Salon de beauté / Barbershop', 'icon' => 'fa-solid fa-scissors', 'desc' => 'Coiffure, soins, rasage'],
        'service'    => ['label' => 'Service',     'icon' => 'fa-solid fa-handshake', 'desc' => 'Consultations, réparations'],
        'other'      => ['label' => 'Autre',       'icon' => 'fa-solid fa-store', 'desc' => 'Ce qui ne rentre dans aucune autre case'],
    ];

    public const THEMES = ['light', 'dark'];

    protected $fillable = [
        'vcard_id', 'tenant_id', 'name', 'alias', 'type', 'tagline', 'description',
        'logo_path', 'cover_path', 'currency', 'whatsapp', 'phone', 'address',
        'pay_page_id', 'accent_color', 'theme', 'show_prices', 'ordering_enabled',
        'is_active', 'views', 'translations', 'hours', 'show_hours', 'timezone', 'delivery_fee',
        'languages', 'service_types', 'table_ordering_enabled', 'show_images', 'require_customer_info',
    ];

    protected $casts = [
        'show_prices'      => 'boolean',
        'ordering_enabled' => 'boolean',
        'is_active'        => 'boolean',
        'views'            => 'integer',
        'translations'     => 'array',
        'hours'            => 'array',
        'show_hours'       => 'boolean',
        'delivery_fee'     => 'decimal:2',
        'languages'        => 'array',
        'service_types'    => 'array',
        'table_ordering_enabled' => 'boolean',
        'show_images'      => 'boolean',
        'require_customer_info' => 'boolean',
    ];

    /** Les seuls champs qu'une traduction peut porter — jamais le prix, jamais l'alias. */
    public const CHAMPS_TRADUISIBLES = ['tagline', 'description'];

    public static function generateAlias(string $base): string
    {
        $slug = Str::slug($base) ?: 'menu';
        $alias = $slug; $i = 1;
        while (static::query()->where('alias', $alias)->exists()) {
            $alias = $slug.'-'.(++$i);
        }
        return $alias;
    }

    public function vcard(): BelongsTo
    {
        return $this->belongsTo(\Modules\Tagtoa\App\Support\Host::vcardClass(), 'vcard_id');
    }

    public function payPage(): BelongsTo
    {
        // Seulement une page ouvrable par le client — voir PaymentPage::scopeServable().
        return $this->belongsTo(PaymentPage::class, 'pay_page_id')->servable();
    }

    /** Types où un même menu peut avoir plusieurs rayons (restaurant + bar) et des boissons alcoolisées. */
    public const SECTIONED_TYPES = ['restaurant', 'cafe', 'bar', 'club', 'lounge', 'hotel'];

    public function supportsSections(): bool
    {
        return in_array($this->type, self::SECTIONED_TYPES, true);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class, 'menu_id')->orderBy('sort');
    }

    public function activeCategories(): HasMany
    {
        return $this->categories()->where('is_active', true);
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'menu_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'menu_id')->latest();
    }

    public function tables(): HasMany
    {
        return $this->hasMany(Table::class, 'menu_id')->orderBy('label');
    }

    public function deliveryZones(): HasMany
    {
        return $this->hasMany(DeliveryZone::class, 'menu_id')->orderBy('sort');
    }

    public function activeDeliveryZones(): HasMany
    {
        return $this->deliveryZones()->where('is_active', true);
    }

    public function getTypeMetaAttribute(): array
    {
        return self::TYPES[$this->type] ?? self::TYPES['other'];
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }

    public function getCoverUrlAttribute(): ?string
    {
        return $this->cover_path ? Storage::disk('public')->url($this->cover_path) : null;
    }

    public function getPublicUrlAttribute(): string
    {
        return url('/menu/'.$this->alias);
    }

    /** Numéro WhatsApp normalisé (chiffres uniquement) pour wa.me. */
    public function getWhatsappDigitsAttribute(): ?string
    {
        return $this->whatsapp ? preg_replace('/\D+/', '', $this->whatsapp) : null;
    }

    /**
     * Le commerce est-il ouvert MAINTENANT ? Sans horaires configurés,
     * toujours vrai — voir BusinessHours::isOpenAt(). Le fuseau retombe sur
     * Haïti : c'est le marché d'origine de TAGTOA, et un menu créé avant
     * l'ajout de ce champ n'en porte aucun.
     */
    public function isOpenNow(): bool
    {
        return BusinessHours::isOpenAt($this->hours, now($this->timezone ?: 'America/Port-au-Prince'));
    }

    /**
     * Le texte de ce champ, dans une langue — le slogan ou la description.
     *
     * Retombe sur le texte de base dès qu'aucune traduction n'existe pour
     * cette langue : un menu sans traduction s'affiche exactement comme avant.
     */
    public function translated(string $champ, ?string $locale = null): string
    {
        return Translatable::resolve($this->translations, $this->{$champ}, $champ,
            $locale ?? \Modules\Tagtoa\App\Support\Locale::current());
    }
}
