<?php

namespace Modules\Tagtoa\App\Http\Controllers\Menu;

use Modules\Tagtoa\App\Exceptions\OrderRuleException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\Tagtoa\App\Models\Menu\Menu;
use Modules\Tagtoa\App\Models\Menu\Order;
use Modules\Tagtoa\App\Models\Menu\Table;
use Modules\Tagtoa\App\Models\Review\Review;
use Modules\Tagtoa\App\Services\Menu\MenuOrderService;
use Modules\Tagtoa\App\Services\Review\ReviewService;
use Modules\Tagtoa\App\Support\Money;

/**
 * TAGTOA MENU — page publique (NFC / QR), pas d'auth.
 */
class PublicController extends Controller
{
    /**
     * Durée de cache des DONNÉES de la page (secondes) — jamais le HTML rendu :
     * la page contient un jeton CSRF lié à la session du visiteur (formulaire de
     * commande) ; mettre en cache le rendu figerait le jeton du premier visiteur
     * et casserait la commande de tous les suivants pendant la fenêtre de cache.
     * On cache donc uniquement les requêtes BD (coûteuses), le rendu Blade
     * (rapide, déjà compilé) reste frais à chaque requête.
     */
    private const PUBLIC_CACHE_TTL = 20;

    public function show(string $alias): View
    {
        $data = Cache::remember("tagtoa:menu:show:$alias", self::PUBLIC_CACHE_TTL, function () use ($alias) {
            $menu = Menu::where('alias', $alias)->where('is_active', true)
                ->with(['payPage', 'activeCategories.availableItems.options.choices', 'activeDeliveryZones'])
                ->firstOrFail();

            $menu->incrementQuietly('views');

            // Catégories non vides uniquement.
            $categories = $menu->activeCategories->filter(fn ($c) => $c->availableItems->isNotEmpty())->values();

            $summary = app(ReviewService::class)->summary('menu', (int) $menu->id);
            $reviews = Review::query()->forSubject('menu', (int) $menu->id)->approved()->latest()->limit(20)->get();

            // HM-2 : types de chambre et tarifs de l'hôtel (vide pour tout autre commerce). Contexte public =
            // portée tenant ouverte : le tenant du menu est filtré EXPLICITEMENT, sur les types ET sur les tarifs.
            // Un commerce qui n'est (plus) pas un hôtel n'affiche pas de chambres, même s'il en a gardé en base.
            $roomTypes = \Modules\Tagtoa\App\Models\Business\Business::whereKey($menu->tenant_id)->value('type') !== 'hotel'
                ? collect()
                : \Modules\Tagtoa\App\Models\Hotel\HotelRoomType::allTenants()
                    ->where('tenant_id', $menu->tenant_id)->where('is_active', true)
                    ->with(['plans' => fn ($q) => $q->where('tenant_id', $menu->tenant_id)->where('is_active', true)])
                    ->orderBy('sort')->orderBy('id')->get()
                    ->filter(fn ($t) => $t->plans->isNotEmpty())->values();

            return compact('menu', 'categories', 'reviews', 'summary', 'roomTypes');
        });

        // Vérification de table : JAMAIS dans le cache ci-dessus, qui est
        // partagé entre tous les visiteurs de CE menu pendant sa fenêtre. Un
        // code de table appartient à CETTE requête précise — le mettre en
        // cache ferait porter le numéro d'un premier client à tous les
        // suivants tant que le cache tient.
        $data['table'] = null;
        // Si le commerce a désactivé la commande par table, un lien de QR
        // resté en circulation ne doit plus rien afficher de spécial — la
        // page se comporte comme si aucun code n'avait été fourni.
        if (($t = request('t')) && ($data['menu']->table_ordering_enabled ?? true)) {
            $data['table'] = Table::where('menu_id', $data['menu']->id)
                ->where('code', $t)->where('is_active', true)->first();
        }

        // H5b : commande depuis une chambre d'hôtel. Vérifié ICI, hors du cache partagé (le jeton appartient à
        // CETTE requête). Un lien invalide n'affiche rien de spécial — la page se comporte comme un menu ordinaire.
        $data['roomToken'] = null;
        if (($r = request('r')) && is_string($r)) {
            try {
                $gate = app(\Modules\Tagtoa\App\Services\Hotel\HotelRoomOrderGate::class)->check($data['menu'], $r);
                $data['table'] = (object) ['label' => $gate['room']->label, 'code' => null, 'room' => true];
                $data['roomToken'] = $r;
            } catch (OrderRuleException $e) {
                // Jeton invalide : page ordinaire. Chambre qui a atteint son plafond : on le DIT, au lieu de laisser
                // l'invité commander « comme n'importe qui » sans lien avec sa chambre.
                $data['roomBusy'] = $e->getMessage() === 'room_busy';
            }
        }

        return view('tagtoa::menu.show', $data);
    }

    /** Capture une commande (prix imposés côté serveur). Renvoie JSON. */
    public function order(Request $request, string $alias): JsonResponse
    {
        $menu = Menu::where('alias', $alias)->where('is_active', true)->with('payPage')->firstOrFail();
        abort_unless($menu->ordering_enabled, 404);

        $data = $request->validate([
            'items'              => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id'         => ['required', 'integer'],
            'items.*.qty'        => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.options'    => ['nullable', 'array', 'max:30'],
            'items.*.options.*'  => ['integer'],
            'order_type'         => ['nullable', 'string', Rule::in(Order::ORDER_TYPES)],
            'tip'                => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'customer_name'      => ['nullable', 'string', 'max:120'],
            'customer_phone'     => ['nullable', 'string', 'max:40'],
            'table_label'        => ['nullable', 'string', 'max:40'],
            // Présent seulement quand le client a scanné le QR d'une vraie
            // table (jamais tapé) — voir MenuOrderService::insertOrder(),
            // qui l'impose sur `table_label` et rejette un code invalide.
            'table_code'         => ['nullable', 'string', 'max:20'],
            // H5b : jeton de chambre d'hôtel, revérifié de bout en bout par HotelRoomOrderGate.
            'room_token'         => ['nullable', 'string', 'max:200'],
            'age_ok'             => ['nullable', 'boolean'],
            'delivery_address'   => ['nullable', 'string', 'max:200'],
            // Repère (« en face du bâtiment », « à côté de l'église ») : facultatif.
            'delivery_reference' => ['nullable', 'string', 'max:200'],
            // Appartenance à CE menu revérifiée dans MenuOrderService — un
            // identifiant d'un autre commerce n'y sera simplement pas trouvé.
            'delivery_zone_id'   => ['nullable', 'integer'],
            'note'               => ['nullable', 'string', 'max:500'],
            'client_uuid'        => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $order = app(MenuOrderService::class)->placeOrder($menu, $data);
        } catch (OrderRuleException $e) {
            $message = match ($e->getMessage()) {
                'out_of_stock'            => __('Un article est en rupture de stock. Ajustez votre commande.'),
                'missing_required_option' => __('Choisissez une option obligatoire pour chaque article.'),
                'closed'                  => __('Ce commerce est fermé pour le moment. Revenez pendant les heures d\'ouverture.'),
                'invalid_table'           => __('Ce QR de table n\'est plus valide. Rechargez la page en le rescannant.'),
                'invalid_room'            => __('Ce lien de chambre n\'est plus valide. Rescannez le QR de votre chambre.'),
                'age_required'            => __('Confirmez que vous avez 18 ans ou plus pour commander de l\'alcool.'),
                'room_busy'               => __('Plusieurs commandes sont déjà en cours pour cette chambre. Contactez la réception.'),
                'missing_customer_info'   => __('Indiquez votre nom et votre téléphone pour commander.'),
                'missing_delivery_info'   => __('Pour une livraison, indiquez votre numéro de téléphone et votre adresse.'),
                'currency_rate_missing'   => __('Le prix d\'un article n\'est plus disponible dans la devise du menu. Rechargez la page.'),
                default                   => __('Votre commande est vide.'),
            };

            return response()->json(['ok' => false, 'message' => $message], 422);
        }

        return response()->json([
            'ok'           => true,
            'reference'    => $order->reference,
            'total'        => Money::format($order->total, $order->currency),
            'track_url'    => route('tagtoa.menu.track', $order->reference),
            'whatsapp_url' => $this->whatsappUrl($menu, $order),
            // UNE seule page « Payer » : passerelles automatiques configurées par
            // le fondateur + moyens manuels du marchand (OrderPayController).
            'pay_url'      => \Modules\Tagtoa\App\Http\Controllers\Pay\OrderPayController::urlFor('menu', $order),
            'checkout_url' => null,
        ]);
    }

    /**
     * « Commander via Agent IA » — mots-clés locaux, aucun appel externe
     * (voir OrderChatParser). Renvoie des SUGGESTIONS pour remplir le
     * panier côté client ; ne crée AUCUNE commande — le prix et la
     * disponibilité de chaque article restent, comme partout ailleurs,
     * relus du catalogue au moment de la vraie commande.
     */
    public function agent(Request $request, string $alias): JsonResponse
    {
        $menu = Menu::where('alias', $alias)->where('is_active', true)->firstOrFail();
        $data = $request->validate(['message' => ['required', 'string', 'max:300']]);

        $catalogue = $menu->items()->where('is_available', true)->get(['id', 'name'])
            ->map(fn ($i) => ['id' => $i->id, 'name' => $i->translated('name')])->all();

        $resultat = \Modules\Tagtoa\App\Support\Menu\OrderChatParser::parse($catalogue, $data['message']);

        return response()->json(['ok' => true] + $resultat);
    }

    /** Page publique de suivi de commande (statut en temps réel, sans auth). */
    public function track(string $reference): View
    {
        $order = Order::where('reference', $reference)->with(['items', 'menu', 'courier'])->firstOrFail();

        return view('tagtoa::menu.track', [
            'order'  => $order,
            'menu'   => $order->menu,
            'payUrl' => \Modules\Tagtoa\App\Http\Controllers\Pay\OrderPayController::urlFor('menu', $order),
        ]);
    }

    /** JSON léger pour le polling de la page de suivi. */
    public function status(string $reference): JsonResponse
    {
        $order = Order::where('reference', $reference)->with('courier')->firstOrFail();

        return response()->json([
            'status'         => $order->status,
            'status_label'   => __($order->status_meta['label']),
            'payment_status' => $order->payment_status,
            // Nom seulement — jamais le téléphone du livreur au client sur
            // une page sans authentification, accessible à quiconque a le lien.
            'courier'        => $order->courier ? ['name' => $order->courier->name] : null,
        ]);
    }

    /* ---------- PWA (installable + hors ligne) ---------------------------
       Même schéma que le POS (PosController::manifest/icon/serviceWorker) :
       manifeste JSON, icône SVG vectorielle (aucun fichier binaire à
       publier), service worker « app shell » — network-first pour la page,
       cache-first pour le reste, GET seulement.

       La connexion en Haïti (et ailleurs) est souvent lente ou coupée : un
       client qui a déjà ouvert une carte doit pouvoir la rouvrir sans
       réseau. Chaque menu a SON PROPRE service worker (scope = /menu/{alias}
       exactement) : la carte du restaurant d'à côté n'est jamais mêlée à la
       sienne, et désinstaller un menu ne touche jamais les autres. -------- */

    /** Manifeste Web App de CE menu — nom, couleur et icône lui appartiennent. */
    public function manifest(string $alias): JsonResponse
    {
        $menu = Menu::where('alias', $alias)->where('is_active', true)->firstOrFail();
        $scope = url('/menu/'.$alias);
        $accent = preg_match('/^#[0-9A-Fa-f]{3,8}$/', (string) $menu->accent_color) ? $menu->accent_color : '#2cb809';

        return response()->json([
            'name'             => $menu->name.' — TAGTOA Menu',
            'short_name'       => Str::limit($menu->name, 12, ''),
            'start_url'        => $scope,
            'scope'            => $scope,
            'display'          => 'standalone',
            'orientation'      => 'portrait-primary',
            'background_color' => $menu->theme === 'dark' ? '#0A0A0A' : '#F5F5F3',
            'theme_color'      => $accent,
            'lang'             => app()->getLocale(),
            'icons'            => [
                ['src' => route('tagtoa.menu.icon', $alias), 'sizes' => 'any', 'type' => 'image/svg+xml', 'purpose' => 'any maskable'],
            ],
        ]);
    }

    /** Icône SVG (vectorielle) — initiale du menu sur sa couleur d'accent. */
    public function icon(string $alias)
    {
        $menu = Menu::where('alias', $alias)->where('is_active', true)->firstOrFail();
        $accent = preg_match('/^#[0-9A-Fa-f]{3,8}$/', (string) $menu->accent_color) ? $menu->accent_color : '#2cb809';
        $lettre = e(Str::upper(Str::substr($menu->name, 0, 1)) ?: 'T');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="512" height="512" viewBox="0 0 512 512">'
            .'<rect width="512" height="512" rx="96" fill="'.$accent.'"/>'
            .'<text x="256" y="256" font-family="sans-serif" font-size="260" font-weight="700" '
            .'fill="#fff" text-anchor="middle" dominant-baseline="central">'.$lettre.'</text>'
            .'</svg>';

        return response($svg, 200)
            ->header('Content-Type', 'image/svg+xml')
            ->header('Cache-Control', 'public, max-age=86400');
    }

    /**
     * Service worker : cache l'enveloppe (app shell) pour un usage hors
     * ligne. Ne touche jamais aux requêtes non-GET : une commande (POST) doit
     * échouer nettement hors ligne pour que la file d'attente côté client
     * (voir show.blade.php) prenne le relais, jamais une réponse mise en
     * cache par erreur qui ferait croire qu'elle est passée.
     */
    public function serviceWorker(string $alias)
    {
        $scope = url('/menu/'.$alias);
        $js = <<<JS
const CACHE = 'tagtoa-menu-{$alias}-v1';
self.addEventListener('install', (e) => self.skipWaiting());
self.addEventListener('activate', (e) => {
    e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
// Network-first pour la navigation (HTML : toujours la carte à jour quand la
// connexion le permet), cache-first pour le reste. GET seulement — une
// commande (POST) n'est jamais interceptée.
self.addEventListener('fetch', (e) => {
    const req = e.request;
    if (req.method !== 'GET') return;
    if (req.mode === 'navigate') {
        e.respondWith(
            fetch(req).then(res => { const c = res.clone(); caches.open(CACHE).then(ca => ca.put(req, c)); return res; })
                      .catch(() => caches.match(req))
        );
        return;
    }
    e.respondWith(
        caches.match(req).then(hit => hit || fetch(req).then(res => {
            if (res && res.status === 200 && (res.type === 'basic' || res.type === 'cors')) {
                const c = res.clone(); caches.open(CACHE).then(ca => ca.put(req, c));
            }
            return res;
        }).catch(() => hit))
    );
});
JS;

        return response($js, 200)
            ->header('Content-Type', 'application/javascript')
            ->header('Service-Worker-Allowed', $scope);
    }

    /** Lien WhatsApp pré-rempli incluant la référence de commande. */
    protected function whatsappUrl(Menu $menu, $order): ?string
    {
        if (! $menu->whatsapp_digits) {
            return null;
        }
        $lines = [__('Bonjour').' '.$menu->name.', '.__('je voudrais commander :')];
        foreach ($order->items as $i) {
            $lines[] = '• '.$i->qty.'x '.$i->name;
        }
        if ($order->table_label) {
            $lines[] = __('N° table (optionnel)').': '.$order->table_label;
        }
        $lines[] = '';
        $lines[] = __('Référence').': '.$order->reference;
        $lines[] = __('Total').': '.Money::format($order->total, $order->currency);

        return 'https://wa.me/'.$menu->whatsapp_digits.'?text='.rawurlencode(implode("\n", $lines));
    }
}
