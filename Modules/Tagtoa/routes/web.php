<?php

use Illuminate\Support\Facades\Route;
use Modules\Tagtoa\App\Http\Controllers\Billing\BillingController;
use Modules\Tagtoa\App\Http\Controllers\Booking\DashboardController as BookingDashboard;
use Modules\Tagtoa\App\Http\Controllers\Booking\PublicController as BookingPublic;
use Modules\Tagtoa\App\Http\Controllers\Event\CheckinController as EventCheckin;
use Modules\Tagtoa\App\Http\Controllers\Event\DashboardController as EventDashboard;
use Modules\Tagtoa\App\Http\Controllers\Event\PublicController as EventPublic;
use Modules\Tagtoa\App\Http\Controllers\Activation\ActivationController;
use Modules\Tagtoa\App\Http\Controllers\Hub\HubController;
use Modules\Tagtoa\App\Http\Controllers\LandingController;
use Modules\Tagtoa\App\Http\Controllers\Links\DashboardController as LinksDashboard;
use Modules\Tagtoa\App\Http\Controllers\Links\PublicController as LinksPublic;
use Modules\Tagtoa\App\Http\Controllers\Loyalty\DashboardController as LoyaltyDashboard;
use Modules\Tagtoa\App\Http\Controllers\Loyalty\PublicController as LoyaltyPublic;
use Modules\Tagtoa\App\Http\Controllers\Menu\DashboardController as MenuDashboard;
use Modules\Tagtoa\App\Http\Controllers\Menu\ItemController as MenuItemController;
use Modules\Tagtoa\App\Http\Controllers\Menu\PublicController as MenuPublic;
use Modules\Tagtoa\App\Http\Controllers\Pay\DashboardController as PayDashboard;
use Modules\Tagtoa\App\Http\Controllers\Pay\PublicController as PayPublic;
use Modules\Tagtoa\App\Http\Controllers\Pos\PosController;
use Modules\Tagtoa\App\Http\Controllers\Site\DashboardController as SiteDashboard;
use Modules\Tagtoa\App\Http\Controllers\Site\PublicController as SitePublic;

/*
|--------------------------------------------------------------------------
| TAGTOA — Web routes (auto-enregistrées par RouteServiceProvider)
|--------------------------------------------------------------------------
| Adapter le middleware 'auth' au besoin (groupe back-office de Biztap).
*/

// ---------- PUBLIC (NFC / QR, pas d'auth) ----------
// Page d'accueil TAGTOA à la racine (remplace l'accueil par défaut).
// La landing TAGTOA remplace l'accueil Biztap sur `/`. On CONSERVE le nom `home`
// (un seul route sur `/`) pour ne pas casser les `route('home')` du back-office
// Biztap (ex. page de login qui plantait avec « Route [home] not defined »).
Route::get('/', [LandingController::class, 'index'])->name('home');
// DOIT rester AVANT `/pay/{alias}` : Laravel retient la première route qui
// correspond, donc déclarée après, « result » était lu comme l'alias d'une page
// de paiement et finissait en 404 — alors que CheckoutController::return() y
// redirige chaque client qui vient de payer en ligne, et que les `cancel_url`
// de Stripe, PayPal et CoinPayments y pointent aussi.
Route::get('/pay/result', [\Modules\Tagtoa\App\Http\Controllers\Pay\CheckoutController::class, 'result'])->name('tagtoa.pay.result');
Route::get('/pay/{alias}', [PayPublic::class, 'show'])->name('tagtoa.pay.show');
// LA page « Payer » d'une commande (menu, boutique) : passerelles automatiques
// configurées par le fondateur + moyens manuels du marchand. Sous /pay/order/,
// donc jamais confondue avec un alias de page de paiement (`/pay/{alias}` n'a
// qu'UN segment après /pay).
Route::get('/pay/order/{type}/{reference}', [\Modules\Tagtoa\App\Http\Controllers\Pay\OrderPayController::class, 'show'])
    ->middleware('throttle:60,1,pay-order')->name('tagtoa.pay.order');
Route::post('/pay/order/{type}/{reference}/claim', [\Modules\Tagtoa\App\Http\Controllers\Pay\OrderPayController::class, 'claim'])
    // 30/min : derrière un réseau mobile partagé, plusieurs clients ont la même adresse IP.
    ->middleware('throttle:30,1,pay-order-claim')->name('tagtoa.pay.order.claim');
Route::get('/pay/{alias}/checkout/{method}', [PayPublic::class, 'checkout'])->middleware('throttle:30,1,pay-checkout')->name('tagtoa.pay.checkout');
// Paiement par CARTE TAGTOA (closed-loop) : tap NFC/UID + PIN → débit instantané.
Route::post('/pay/{alias}/card/charge', [PayPublic::class, 'cardCharge'])->middleware('throttle:20,1,pay-card-charge')->name('tagtoa.pay.card.charge');
// Recharge EN LIGNE d'une carte TAGTOA par le titulaire (public).
Route::get('/card/recharge', [\Modules\Tagtoa\App\Http\Controllers\Card\PublicController::class, 'recharge'])->name('tagtoa.card.recharge');
Route::post('/card/recharge', [\Modules\Tagtoa\App\Http\Controllers\Card\PublicController::class, 'start'])->middleware('throttle:20,1,card-recharge')->name('tagtoa.card.recharge.start');
// Paiement en ligne via passerelle API (MonCash…). Public.
// (`/pay/result` est déclarée plus haut, avant `/pay/{alias}` — voir le commentaire.)
Route::get('/pay/checkout/{gateway}/{type}/{orderId}', [\Modules\Tagtoa\App\Http\Controllers\Pay\CheckoutController::class, 'start'])->middleware('throttle:30,1,pay-online-start')->name('tagtoa.pay.online.start');
Route::get('/pay/{gateway}/return', [\Modules\Tagtoa\App\Http\Controllers\Pay\CheckoutController::class, 'return'])->name('tagtoa.pay.online.return');
Route::post('/pay/{gateway}/webhook', [\Modules\Tagtoa\App\Http\Controllers\Pay\CheckoutController::class, 'webhook'])->middleware('throttle:60,1,pay-online-webhook')->name('tagtoa.pay.online.webhook');
Route::get('/loyalty/card/{token}', [LoyaltyPublic::class, 'show'])->middleware('throttle:60,1,loyalty-card')->name('tagtoa.loyalty.card');
Route::get('/links/{alias}', [LinksPublic::class, 'show'])->middleware('throttle:120,1,links-show')->name('tagtoa.links.show');
// Débit borné : l'identifiant est séquentiel, donc énumérable. Le plafond
// ne rend pas l'énumération impossible, il la rend lente et visible.
Route::get('/links/go/{link}', [LinksPublic::class, 'go'])->middleware('throttle:60,1,links-go')->name('tagtoa.links.go');
Route::get('/site/{alias}', [SitePublic::class, 'show'])->name('tagtoa.site.show');
// Page de paiement hébergée pour un paiement créé via l'API développeur.
Route::get('/pay/i/{reference}', [PayPublic::class, 'apiCheckout'])->name('tagtoa.pay.api.checkout');
// SMART STAND — ce qui se passe quand on scanne le QR ou qu'on approche le
// téléphone. Route PUBLIQUE : c'est un client attablé, pas un marchand
// connecté. Débit large : c'est la requête la plus fréquente de la plateforme.
Route::get('/s/{standId}', [\Modules\Tagtoa\App\Http\Controllers\Stand\StandPublicController::class, 'show'])
    ->middleware('throttle:300,1,stand-scan')->name('tagtoa.stand.show');
// HC-1 — service worker de la messagerie (la page de conversation s'ouvre même sans réseau). Déclaré AVANT `/h/{standId}` :
// sinon « sw.js » serait lu comme l'identifiant d'un support.
Route::get('/h/sw.js', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ChatController::class, 'serviceWorker'])
    ->middleware('throttle:120,1,hotel-chat-sw')->name('tagtoa.hotel.chat.sw');
// H4 — portail de la chambre d'hôtel derrière le QR. Public ; TOUT est revérifié à chaque requête.
Route::get('/h/{standId}', [\Modules\Tagtoa\App\Http\Controllers\Hotel\PortalController::class, 'show'])
    ->middleware('throttle:300,1,hotel-portal')->name('tagtoa.hotel.portal');
// H5 — demandes de l'invité (sans compte). Création : jeton récent + plafonds ; suivi : référence + secret de 128 bits.
Route::post('/h/{standId}/request', [\Modules\Tagtoa\App\Http\Controllers\Hotel\PortalController::class, 'request'])
    ->middleware('throttle:60,1,hotel-request')->name('tagtoa.hotel.request');
// HC-1 — messagerie invité ↔ réception (sans compte). Ouverture : jeton récent + plafonds ; ensuite référence + secret de 128 bits.
// Les lectures (toutes les 3 s tant que la conversation est ouverte) ont un plafond par ADRESSE très large — un Wi-Fi d'hôtel partage
// la sienne entre des dizaines d'invités — et un vrai plafond par CONVERSATION dans le contrôleur.
Route::post('/h/{standId}/chat', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ChatController::class, 'start'])
    ->middleware('throttle:60,1,hotel-chat-start')->name('tagtoa.hotel.chat.start');
Route::get('/h/chat/{reference}/{secret}', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ChatController::class, 'show'])
    ->middleware('throttle:300,1,hotel-chat')->name('tagtoa.hotel.chat');
Route::get('/h/chat/{reference}/{secret}/feed', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ChatController::class, 'feed'])
    ->middleware('throttle:3000,1,hotel-chat-feed')->name('tagtoa.hotel.chat.feed');
Route::post('/h/chat/{reference}/{secret}/send', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ChatController::class, 'send'])
    ->middleware('throttle:600,1,hotel-chat-send')->name('tagtoa.hotel.chat.send');
Route::get('/h/track/{reference}/{secret}', [\Modules\Tagtoa\App\Http\Controllers\Hotel\PortalController::class, 'track'])
    ->middleware('throttle:120,1,hotel-track')->name('tagtoa.hotel.track');
Route::post('/h/track/{reference}/{secret}/cancel', [\Modules\Tagtoa\App\Http\Controllers\Hotel\PortalController::class, 'cancel'])
    ->middleware('throttle:30,1,hotel-cancel')->name('tagtoa.hotel.track.cancel');   // pas de contrainte de forme : le contrôleur répond TOUJOURS la même 404
// HM-3 — demande de réservation de chambre (sans compte, sans paiement). Création depuis la page publique de l'hôtel ;
// suivi et annulation par référence + secret de 128 bits. Compteurs de limitation séparés (préfixes).
Route::post('/menu/{alias}/reserve', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ReservationController::class, 'reserve'])
    ->middleware('throttle:10,1,hotel-reserve')->name('tagtoa.menu.reserve');
Route::get('/h/r/{reference}/{secret}', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ReservationController::class, 'track'])
    ->middleware('throttle:120,1,hotel-resv-track')->name('tagtoa.hotel.reservation.track');
Route::post('/h/r/{reference}/{secret}/cancel', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ReservationController::class, 'cancel'])
    ->middleware('throttle:30,1,hotel-resv-cancel')->name('tagtoa.hotel.reservation.cancel');
Route::get('/s/{standId}/status', [\Modules\Tagtoa\App\Http\Controllers\Stand\StandPublicController::class, 'status'])
    ->middleware('throttle:60,1,stand-status')->name('tagtoa.stand.status');
// Vérifier le code gratté : SANS compte, et fortement limité — c'est la seule
// porte par laquelle on pourrait tenter de deviner un code.
Route::post('/s/{standId}/verify', [\Modules\Tagtoa\App\Http\Controllers\Stand\StandPublicController::class, 'verify'])
    ->middleware('throttle:20,1,stand-verify')->name('tagtoa.stand.verify');

Route::get('/menu/{alias}', [MenuPublic::class, 'show'])->name('tagtoa.menu.show');
Route::get('/menu/order/{reference}', [MenuPublic::class, 'track'])->middleware('throttle:60,1,menu-track')->name('tagtoa.menu.track');
Route::get('/menu/order/{reference}/status', [MenuPublic::class, 'status'])->middleware('throttle:600,1,menu-status')->name('tagtoa.menu.track.status');

// PWA (installable + hors ligne) — un client dont la connexion est mauvaise
// ou coupée doit pouvoir rouvrir une carte déjà vue. Public : c'est le client
// qui installe, jamais le marchand connecté (voir POS pour l'équivalent
// back-office, protégé lui par le garde du dashboard).
Route::get('/menu/{alias}/app.webmanifest', [MenuPublic::class, 'manifest'])->name('tagtoa.menu.manifest');
Route::get('/menu/{alias}/sw.js', [MenuPublic::class, 'serviceWorker'])->name('tagtoa.menu.sw');
Route::get('/menu/{alias}/icon.svg', [MenuPublic::class, 'icon'])->name('tagtoa.menu.icon');
Route::get('/store/{alias}', [\Modules\Tagtoa\App\Http\Controllers\Store\PublicController::class, 'show'])->name('tagtoa.store.show');
Route::get('/events', [EventPublic::class, 'index'])->name('tagtoa.events.index');
Route::get('/event/{alias}', [EventPublic::class, 'show'])->name('tagtoa.event.show');
Route::get('/event/order/{reference}', [EventPublic::class, 'order'])->middleware('throttle:60,1,event-order')->name('tagtoa.event.order');
// Paiement d'une commande de billets par Carte TAGTOA (closed-loop).
Route::post('/event/order/{reference}/card-pay', [EventPublic::class, 'cardPay'])->middleware('throttle:20,1,event-card-pay')->name('tagtoa.event.order.card');
Route::get('/event/ticket/{code}', [EventPublic::class, 'ticket'])->middleware('throttle:60,1,event-ticket')->name('tagtoa.event.ticket');
Route::get('/event/wallet/receipt/{reference}', [EventPublic::class, 'walletReceipt'])->middleware('throttle:30,1,event-receipt')->name('tagtoa.event.wallet.receipt');
Route::get('/book/{alias}', [BookingPublic::class, 'show'])->name('tagtoa.booking.show');

// Assets tiers auto-hébergés (souverains) — servis depuis notre origine, pas
// de CDN. Public : le scanner et le terminal staff en ont besoin sans auth.
Route::get('/tagtoa-asset/{file}', [\Modules\Tagtoa\App\Http\Controllers\Asset\AssetController::class, 'vendor'])
    ->where('file', '[A-Za-z0-9._-]+')->name('tagtoa.asset');

// Vidage OPcache post-déploiement (voir OpcacheController) — jeton requis,
// désactivée par défaut (TAGTOA_OPCACHE_RESET_TOKEN vide). Throttle serré :
// appelée une seule fois par déploiement, jamais par un visiteur normal.
Route::get('/tagtoa-ops/opcache-reset/{token}', [\Modules\Tagtoa\App\Http\Controllers\Ops\OpcacheController::class, 'reset'])
    ->middleware('throttle:10,1')->name('tagtoa.ops.opcache-reset');

// Écritures publiques : rate-limit (anti-spam / anti-DoS / anti-épuisement disque).
// Compteur PROPRE à ces écritures publiques (Menu, preuve de paiement, billets, réservations) : sans préfixe, tous les `throttle:N,1` d'une même adresse partagent
// UN seul compteur (clé = domaine|IP), et derrière le Wi-Fi d'un hôtel les scans de chambres bloquaient les commandes.
Route::middleware('throttle:40,1,public-writes')->group(function () {
    Route::post('/pay/{alias}/submit-proof', [PayPublic::class, 'submitProof'])->name('tagtoa.pay.submit-proof');
    Route::post('/menu/{alias}/order', [MenuPublic::class, 'order'])->name('tagtoa.menu.order');
    // « Commander via Agent IA » — mots-clés locaux (OrderChatParser), aucun
    // service externe, aucune commande créée : ne fait que suggérer.
    Route::post('/menu/{alias}/agent', [MenuPublic::class, 'agent'])->name('tagtoa.menu.agent');
    Route::post('/event/{alias}/buy', [EventPublic::class, 'buy'])->name('tagtoa.event.buy');
    Route::post('/book/{alias}/reserve', [BookingPublic::class, 'reserve'])->name('tagtoa.booking.reserve');
    Route::post('/reviews', [\Modules\Tagtoa\App\Http\Controllers\Review\PublicController::class, 'store'])->name('tagtoa.reviews.store');
    Route::post('/store/{alias}/order', [\Modules\Tagtoa\App\Http\Controllers\Store\PublicController::class, 'order'])->name('tagtoa.store.order');
});

// Terminal STAFF terrain (auth par PIN scopée événement — pas de login Laravel).
// Rate-limit plus large : le check-in aux portes est intense mais borné par appareil.
Route::prefix('event/staff/{alias}')->name('tagtoa.event.staff.')->middleware('throttle:120,1')->group(function () {
    $staffTerminal = \Modules\Tagtoa\App\Http\Controllers\Event\StaffTerminalController::class;
    Route::get('/', [$staffTerminal, 'terminal'])->name('terminal');
    Route::post('/login', [$staffTerminal, 'login'])->name('login');
    Route::post('/logout', [$staffTerminal, 'logout'])->name('logout');
    Route::post('/checkin', [$staffTerminal, 'checkin'])->name('checkin');
    Route::post('/sync', [$staffTerminal, 'sync'])->name('sync');
    Route::post('/sell', [$staffTerminal, 'sell'])->name('sell');
    Route::post('/pickup', [$staffTerminal, 'pickup'])->name('pickup');
});

// ---------- DASHBOARD (back-office marchand) ----------
// Middleware aligné sur le back-office Biztap (confirmé dans routes/web.php) :
// auth + valid.user + role:admin + multi_tenant (initialise le tenant courant
// pour Host::accountId()). Retirer/adapter si votre groupe diffère.
// RequireTenant (CS-11b) : sans commerce, le tableau de bord reste fermé — sinon
// la portée automatique, ouverte quand Tenant::id() est null, montrerait TOUT.
Route::middleware(['auth', 'valid.user', 'role:admin|super_admin', 'multi_tenant', \Modules\Tagtoa\App\Http\Middleware\RequireTenant::class])->prefix('tagtoa')->group(function () {

    // Accueil sur /tagtoa/home (le segment unique /tagtoa entre en conflit avec
    // la route vcard {alias} de Biztap). /tagtoa redirige vers /tagtoa/home.
    Route::get('/', fn () => redirect('/tagtoa/home'));
    Route::get('/home', [HubController::class, 'index'])->name('tagtoa.hub');

    // Onboarding « Commencer » : première page en 30 secondes.
    Route::get('/start', [\Modules\Tagtoa\App\Http\Controllers\Hub\OnboardingController::class, 'index'])->name('tagtoa.start');
    Route::post('/start', [\Modules\Tagtoa\App\Http\Controllers\Hub\OnboardingController::class, 'store'])->name('tagtoa.start.store');

    // PAY — moyens de paiement du marchand, configurés une seule fois.
    // Hors du groupe « dashboard » : ils ne dépendent d'aucun lien, d'où un nom
    // court (tagtoa.pay.methods) et une déclaration AVANT /pay/{id} pour que le
    // segment « methods » ne soit jamais capturé comme identifiant de lien.
    Route::get('/pay/methods', [\Modules\Tagtoa\App\Http\Controllers\Pay\MethodsController::class, 'index'])->name('tagtoa.pay.methods');
    Route::put('/pay/methods', [\Modules\Tagtoa\App\Http\Controllers\Pay\MethodsController::class, 'update'])->name('tagtoa.pay.methods.update');

    // PAY
    Route::prefix('pay')->name('tagtoa.pay.dashboard.')->group(function () {
        Route::get('/', [PayDashboard::class, 'index'])->name('index');
        Route::get('/create', [PayDashboard::class, 'create'])->name('create');
        Route::post('/', [PayDashboard::class, 'store'])->name('store');
        Route::get('/{id}/edit', [PayDashboard::class, 'edit'])->name('edit');
        Route::put('/{id}', [PayDashboard::class, 'update'])->name('update');
        Route::delete('/{id}', [PayDashboard::class, 'destroy'])->name('destroy');
        Route::get('/{id}/proofs', [PayDashboard::class, 'proofs'])->name('proofs');
        Route::get('/{id}/share', [PayDashboard::class, 'share'])->name('share');
        Route::get('/{id}/report', [PayDashboard::class, 'report'])->name('report');
        Route::get('/proofs/{id}/image', [PayDashboard::class, 'proofImage'])->name('proof.image');
        Route::post('/proofs/{id}/approve', [PayDashboard::class, 'approveProof'])->name('proofs.approve');
        Route::post('/proofs/{id}/reject', [PayDashboard::class, 'rejectProof'])->name('proofs.reject');
    });

    // SITE (création de site web par abonnement)
    Route::prefix('site')->name('tagtoa.site.dashboard.')->group(function () {
        Route::get('/', [SiteDashboard::class, 'index'])->name('index');
        Route::get('/create', [SiteDashboard::class, 'create'])->name('create');
        Route::post('/', [SiteDashboard::class, 'store'])->name('store');
        Route::get('/{id}/edit', [SiteDashboard::class, 'edit'])->name('edit');
        Route::put('/{id}', [SiteDashboard::class, 'update'])->name('update');
        Route::delete('/{id}', [SiteDashboard::class, 'destroy'])->name('destroy');
    });

    // STORE (boutique en ligne / e-commerce)
    Route::prefix('store')->name('tagtoa.store.dashboard.')->group(function () {
        $storeDash = \Modules\Tagtoa\App\Http\Controllers\Store\DashboardController::class;
        Route::get('/', [$storeDash, 'index'])->name('index');
        Route::get('/create', [$storeDash, 'create'])->name('create');
        Route::post('/', [$storeDash, 'store'])->name('store');
        Route::get('/{id}/edit', [$storeDash, 'edit'])->name('edit');
        Route::put('/{id}', [$storeDash, 'update'])->name('update');
        Route::delete('/{id}', [$storeDash, 'destroy'])->name('destroy');
        Route::get('/{id}/orders', [$storeDash, 'orders'])->name('orders');
        Route::post('/orders/{orderId}/status', [$storeDash, 'setStatus'])->name('orders.status');
        Route::post('/orders/{orderId}/paid', [$storeDash, 'markPaid'])->name('orders.paid');
    });

    // MENU (restaurant, club, lounge, hôtel, bar, café…)
    Route::prefix('menu')->name('tagtoa.menu.dashboard.')->group(function () {
        Route::get('/', [MenuDashboard::class, 'index'])->name('index');
        Route::get('/create', [MenuDashboard::class, 'create'])->name('create');
        // Même création que /create, en assistant à sept étapes.
        Route::get('/wizard', [MenuDashboard::class, 'wizard'])->name('wizard');

        // LE MENU SANS NUMÉRO — même raison que « la caisse sans numéro »
        // côté POS (PosController::caisseCourante()) : un commerce n'a qu'UN
        // menu, la sidebar peut donc lier directement ces écrans sans
        // connaître son id. Déclarées AVANT /{id}/… pour la même raison que
        // là-bas : ne jamais laisser prendre un mot pour un numéro.
        Route::get('/orders', [MenuDashboard::class, 'currentOrders'])->name('orders.current');
        // Pastille + son sur TOUTES les pages du tableau de bord (voir partials/order-alert).
        Route::get('/orders/alerts', [MenuDashboard::class, 'alerts'])->name('orders.alerts');
        Route::get('/kitchen', [MenuDashboard::class, 'currentKitchen'])->name('kitchen.current')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':kitchen');
        Route::get('/delivery', [MenuDashboard::class, 'currentDelivery'])->name('delivery.current')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':delivery');
        Route::get('/tables', [MenuDashboard::class, 'currentTables'])->name('tables.current')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':tables');
        Route::get('/items', [MenuItemController::class, 'currentIndex'])->name('items.current');

        Route::post('/', [MenuDashboard::class, 'store'])->name('store');
        Route::get('/{id}/edit', [MenuDashboard::class, 'edit'])->name('edit');
        Route::put('/{id}', [MenuDashboard::class, 'update'])->name('update');
        Route::delete('/{id}', [MenuDashboard::class, 'destroy'])->name('destroy');

        // PRODUITS — écran à part, SANS les champs de l'établissement ni du
        // menu (voir ItemController) : « Ajouter un produit » n'ouvrait avant
        // que le même formulaire que créer/modifier l'établissement.
        Route::get('/{id}/items', [MenuItemController::class, 'index'])->whereNumber('id')->name('items.index');
        Route::get('/{id}/items/create', [MenuItemController::class, 'create'])->whereNumber('id')->name('items.create');
        Route::post('/{id}/items', [MenuItemController::class, 'store'])->whereNumber('id')->name('items.store');
        Route::get('/{id}/items/{itemId}/edit', [MenuItemController::class, 'edit'])
            ->whereNumber(['id', 'itemId'])->name('items.edit');
        Route::put('/{id}/items/{itemId}', [MenuItemController::class, 'update'])
            ->whereNumber(['id', 'itemId'])->name('items.update');

        // Supprimer est un acte à part, jamais un effet de bord de
        // l'enregistrement — même règle qu'au comptoir (0.1b).
        Route::delete('/{id}/items/{itemId}', [MenuDashboard::class, 'destroyItem'])
            ->whereNumber(['id', 'itemId'])->name('items.destroy');
        Route::delete('/{id}/categories/{categoryId}', [MenuDashboard::class, 'destroyCategory'])
            ->whereNumber(['id', 'categoryId'])->name('categories.destroy');
        Route::get('/{id}/orders', [MenuDashboard::class, 'orders'])->name('orders');
        Route::post('/orders/{order}/status', [MenuDashboard::class, 'setStatus'])->name('orders.status');
        Route::post('/orders/{order}/paid', [MenuDashboard::class, 'markPaid'])->name('orders.paid');
        Route::get('/{id}/orders/feed', [MenuDashboard::class, 'ordersFeed'])->name('orders.feed');

        // Tables vérifiées par QR/NFC — voir Table::generateCode().
        Route::get('/{id}/tables', [MenuDashboard::class, 'tables'])->name('tables')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':tables');
        Route::post('/{id}/tables', [MenuDashboard::class, 'storeTable'])->name('tables.store')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':tables');
        Route::delete('/{id}/tables/{tableId}', [MenuDashboard::class, 'destroyTable'])
            ->whereNumber(['id', 'tableId'])->name('tables.destroy')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':tables');
        Route::get('/{id}/tables/{tableId}/poster', [MenuDashboard::class, 'tablePoster'])
            ->whereNumber(['id', 'tableId'])->name('tables.poster')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':tables');

        // Écran cuisine : lecture seule, pensé pour rester ouvert toute la
        // journée sur une tablette au-dessus du plan de travail — pas un
        // écran qu'on navigue, un écran qu'on surveille du coin de l'œil.
        Route::get('/{id}/kitchen', [MenuDashboard::class, 'kitchen'])->name('kitchen')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':kitchen');
        Route::get('/{id}/kitchen/feed', [MenuDashboard::class, 'kitchenFeed'])->name('kitchen.feed')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':kitchen');
        Route::post('/{id}/kitchen/orders/{orderId}/advance', [MenuDashboard::class, 'kitchenAdvance'])
            ->whereNumber(['id', 'orderId'])->name('kitchen.advance')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':kitchen');
        // Identification (PIN) partagée par la cuisine ET la caisse — un seul
        // « qui opère ce menu » par navigateur (StaffService::forMenu()),
        // distinct du login caisse POS (tagtoa_pos_staff).
        Route::post('/{id}/staff/login', [MenuDashboard::class, 'kitchenStaffLogin'])
            ->middleware('throttle:10,1')->name('staff.login');
        Route::post('/{id}/staff/logout', [MenuDashboard::class, 'kitchenStaffLogout'])->name('staff.logout');

        // Écran caisse : complète le cycle ouvert par la cuisine — sert et
        // encaisse une commande « Prête », jamais avant. Jamais les commandes
        // livraison (voir counterFeed()) : elles suivent l'écran livraison.
        Route::get('/{id}/counter', [MenuDashboard::class, 'counter'])->name('counter')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':kitchen');
        Route::get('/{id}/counter/feed', [MenuDashboard::class, 'counterFeed'])->name('counter.feed')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':kitchen');
        Route::post('/{id}/counter/orders/{orderId}/complete', [MenuDashboard::class, 'counterComplete'])
            ->whereNumber(['id', 'orderId'])->name('counter.complete')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':kitchen');

        // Écran livraison : assigner un livreur (patron/gérant), puis
        // récupérée → livrée (le livreur assigné, ou le patron/gérant).
        Route::get('/{id}/delivery', [MenuDashboard::class, 'delivery'])->name('delivery')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':delivery');
        Route::get('/{id}/delivery/feed', [MenuDashboard::class, 'deliveryFeed'])->name('delivery.feed')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':delivery');
        Route::post('/{id}/delivery/orders/{orderId}/courier', [MenuDashboard::class, 'assignCourier'])
            ->whereNumber(['id', 'orderId'])->name('delivery.assign')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':delivery');
        Route::post('/{id}/delivery/orders/{orderId}/advance', [MenuDashboard::class, 'deliveryAdvance'])
            ->whereNumber(['id', 'orderId'])->name('delivery.advance')
            ->middleware(\Modules\Tagtoa\App\Http\Middleware\RequireFeature::class.':delivery');
    });

    // LOYALTY
    Route::prefix('loyalty')->name('tagtoa.loyalty.dashboard.')->group(function () {
        Route::get('/', [LoyaltyDashboard::class, 'index'])->name('index');
        Route::get('/create', [LoyaltyDashboard::class, 'create'])->name('create');
        Route::post('/', [LoyaltyDashboard::class, 'store'])->name('store');
        Route::get('/{id}/edit', [LoyaltyDashboard::class, 'edit'])->name('edit');
        Route::put('/{id}', [LoyaltyDashboard::class, 'update'])->name('update');
        Route::get('/{id}/cards', [LoyaltyDashboard::class, 'cards'])->name('cards');
        Route::get('/{id}/report', [LoyaltyDashboard::class, 'report'])->name('report');
        Route::post('/{id}/cards', [LoyaltyDashboard::class, 'issueCard'])->name('cards.issue');
        Route::post('/cards/{id}/top-up', [LoyaltyDashboard::class, 'topUp'])->name('cards.topup');
        Route::post('/cards/{id}/redeem', [LoyaltyDashboard::class, 'redeem'])->name('cards.redeem');
        Route::post('/{id}/rewards', [LoyaltyDashboard::class, 'storeReward'])->name('rewards.store');
    });

    // LINKS
    Route::prefix('links')->name('tagtoa.links.dashboard.')->group(function () {
        Route::get('/', [LinksDashboard::class, 'index'])->name('index');
        Route::get('/create', [LinksDashboard::class, 'create'])->name('create');
        Route::post('/', [LinksDashboard::class, 'store'])->name('store');
        Route::get('/{id}/edit', [LinksDashboard::class, 'edit'])->name('edit');
        Route::put('/{id}', [LinksDashboard::class, 'update'])->name('update');
        Route::delete('/{id}', [LinksDashboard::class, 'destroy'])->name('destroy');
    });

    // EVENT
    Route::prefix('event')->name('tagtoa.event.dashboard.')->group(function () {
        Route::get('/', [EventDashboard::class, 'index'])->name('index');
        Route::get('/create', [EventDashboard::class, 'create'])->name('create');
        Route::post('/', [EventDashboard::class, 'store'])->name('store');
        Route::get('/{id}/edit', [EventDashboard::class, 'edit'])->name('edit');
        Route::put('/{id}', [EventDashboard::class, 'update'])->name('update');
        Route::get('/{id}/orders', [EventDashboard::class, 'orders'])->name('orders');
        Route::get('/{id}/orders/export', [EventDashboard::class, 'exportOrders'])->name('orders.export');
        Route::post('/{id}/orders/{orderId}/paid', [EventDashboard::class, 'markOrderPaid'])->name('orders.paid');
        // Invités VIP (billets offerts, hors panier)
        Route::get('/{id}/guests', [EventDashboard::class, 'guests'])->name('guests');
        Route::post('/{id}/guests', [EventDashboard::class, 'inviteGuest'])->name('guests.invite');
        // Statistiques de livraison des confirmations (achat, entrée)
        Route::get('/{id}/deliveries', [EventDashboard::class, 'deliveries'])->name('deliveries');
        Route::get('/{id}/scanner', [EventCheckin::class, 'scanner'])->name('scanner');
        Route::post('/{id}/scan', [EventCheckin::class, 'scan'])->name('scan');
        Route::post('/{id}/scan-nfc', [EventCheckin::class, 'scanNfc'])->name('scan.nfc');
        Route::post('/{id}/sync', [EventCheckin::class, 'sync'])->name('sync');
        Route::get('/{id}/checkin-report', [EventCheckin::class, 'report'])->name('checkin.report');
        Route::get('/{id}/checkin-stats', [EventCheckin::class, 'stats'])->name('checkin.stats');
        Route::get('/{id}/badges', [EventCheckin::class, 'badges'])->name('badges');
        // Import de billets DÉJÀ IMPRIMÉS (hors système) — festival avec stock physique.
        Route::get('/{id}/tickets/import', [EventDashboard::class, 'ticketsImport'])->name('tickets.import');
        Route::post('/{id}/tickets/import', [EventDashboard::class, 'ticketsImportStore'])->name('tickets.import.store');
        Route::post('/{id}/tickets/scan-import', [EventDashboard::class, 'ticketsScanImport'])->name('tickets.scan-import');
        Route::delete('/{id}/tickets/{ticketId}', [EventDashboard::class, 'ticketsDestroy'])->name('tickets.destroy');
        // WALLET closed-loop (double-entry)
        Route::get('/{id}/wallet', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'index'])->name('wallet');
        Route::get('/{id}/wallet/terminal', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'terminal'])->name('wallet.terminal');
        Route::post('/{id}/wallet/vendor', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'addVendor'])->name('wallet.vendor');
        Route::post('/{id}/wallet/tag', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'issueTag'])->name('wallet.tag');
        Route::post('/{id}/wallet/encode', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'encode'])->name('wallet.encode');
        Route::get('/{id}/wallet/mass-encode', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'massEncode'])->name('wallet.mass-encode');
        Route::post('/{id}/wallet/encode-json', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'encodeJson'])->name('wallet.encode-json');
        Route::post('/{id}/wallet/settings', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'settings'])->name('wallet.settings');
        Route::post('/{id}/wallet/topup', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'topUp'])->name('wallet.topup');
        Route::post('/{id}/wallet/payout', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'payout'])->name('wallet.payout');
        Route::post('/{id}/wallet/resolve', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'resolve'])->name('wallet.resolve');
        Route::post('/{id}/wallet/charge', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'charge'])->name('wallet.charge');
        Route::get('/{id}/wallet/export', [\Modules\Tagtoa\App\Http\Controllers\Event\WalletController::class, 'export'])->name('wallet.export');
        // STAFF terrain (création/PIN par l'organisateur uniquement)
        Route::get('/{id}/staff', [\Modules\Tagtoa\App\Http\Controllers\Event\StaffController::class, 'index'])->name('staff');
        Route::post('/{id}/staff', [\Modules\Tagtoa\App\Http\Controllers\Event\StaffController::class, 'store'])->name('staff.store');
        Route::post('/{id}/staff/{staffId}/toggle', [\Modules\Tagtoa\App\Http\Controllers\Event\StaffController::class, 'toggle'])->name('staff.toggle');
        Route::post('/{id}/staff/{staffId}/pin', [\Modules\Tagtoa\App\Http\Controllers\Event\StaffController::class, 'resetPin'])->name('staff.pin');
        Route::delete('/{id}/staff/{staffId}', [\Modules\Tagtoa\App\Http\Controllers\Event\StaffController::class, 'destroy'])->name('staff.destroy');
        Route::post('/{id}/staff/conflicts/{conflictId}/resolve', [\Modules\Tagtoa\App\Http\Controllers\Event\StaffController::class, 'resolveConflict'])->name('staff.conflict.resolve');
        Route::get('/{id}/staff/export', [\Modules\Tagtoa\App\Http\Controllers\Event\StaffController::class, 'export'])->name('staff.export');
        Route::get('/{id}/staff/sales/export', [\Modules\Tagtoa\App\Http\Controllers\Event\StaffController::class, 'exportSales'])->name('staff.sales.export');
    });

    // MON COMMERCE — le déclarer, le modifier, passer de l'un à l'autre.
    // HÔTEL (H2/H3) — chambres et services. Réservé au commerce de type « hôtel » (RoomController::hotel()).
    Route::prefix('hotel')->name('tagtoa.hotel.')->group(function () {
        // Page d'accueil de l'hôtel : démarrage pas à pas (ou création / ouverture de l'hôtel du compte).
        Route::get('/', [\Modules\Tagtoa\App\Http\Controllers\Hotel\HotelHomeController::class, 'index'])->name('home');
        Route::get('/rooms', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RoomController::class, 'index'])->name('rooms');
        Route::post('/rooms', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RoomController::class, 'store'])->name('rooms.store');
        Route::post('/rooms/bulk', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RoomController::class, 'bulk'])->name('rooms.bulk');
        Route::put('/rooms/{id}', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RoomController::class, 'update'])->whereNumber('id')->name('rooms.update');
        Route::post('/rooms/{id}/toggle', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RoomController::class, 'toggle'])->whereNumber('id')->name('rooms.toggle');
        // H4 — support QR/NFC de la chambre (Smart Stand) : activer, remplacer, révoquer.
        Route::post('/rooms/{id}/support', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RoomController::class, 'attachSupport'])->whereNumber('id')->middleware('throttle:20,1')->name('rooms.support.attach');
        Route::post('/rooms/{id}/support/replace', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RoomController::class, 'replaceSupport'])->whereNumber('id')->middleware('throttle:20,1')->name('rooms.support.replace');
        Route::post('/rooms/{id}/support/revoke', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RoomController::class, 'revokeSupport'])->whereNumber('id')->middleware('throttle:20,1')->name('rooms.support.revoke');
        // H6 — écran du PERSONNEL (code personnel ; l'équipe décide de ce qu'il voit).
        $board = \Modules\Tagtoa\App\Http\Controllers\Hotel\StaffBoardController::class;
        Route::get('/board', [$board, 'index'])->name('board');
        Route::post('/board/login', [$board, 'login'])->middleware('throttle:20,1')->name('board.login');
        Route::post('/board/logout', [$board, 'logout'])->name('board.logout');
        Route::get('/board/alerts', [$board, 'alerts'])->middleware('throttle:60,1')->name('board.alerts');
        Route::post('/board/{id}/status', [$board, 'status'])->whereNumber('id')->name('board.status');
        Route::post('/board/reservations/{id}/status', [$board, 'reservationStatus'])->whereNumber('id')->name('board.reservation.status');
        // HC-1 — messagerie avec les invités (réception, gérant, patron).
        $chat = \Modules\Tagtoa\App\Http\Controllers\Hotel\ChatBoardController::class;
        Route::get('/board/messages', [$chat, 'index'])->name('board.messages');
        Route::get('/board/messages/{id}', [$chat, 'show'])->whereNumber('id')->name('board.thread');
        Route::get('/board/messages/{id}/feed', [$chat, 'feed'])->whereNumber('id')->middleware('throttle:240,1')->name('board.thread.feed');
        Route::post('/board/messages/{id}/reply', [$chat, 'reply'])->whereNumber('id')->middleware('throttle:120,1')->name('board.thread.reply');
        Route::post('/board/messages/{id}/close', [$chat, 'close'])->whereNumber('id')->middleware('throttle:60,1')->name('board.thread.close');
        // H5 — demandes des invités (liste et traitement). Rôles du personnel et alertes : H6.
        Route::get('/requests', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RequestController::class, 'index'])->name('requests');
        Route::post('/requests/bulk', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RequestController::class, 'bulk'])->name('requests.bulk');
        Route::post('/requests/{id}/status', [\Modules\Tagtoa\App\Http\Controllers\Hotel\RequestController::class, 'status'])->whereNumber('id')->name('requests.status');
        // HM-2 — types de chambre et tarifs (nuit / moment) avec ce qui est inclus.
        $rt = \Modules\Tagtoa\App\Http\Controllers\Hotel\RoomTypeController::class;
        Route::get('/room-types', [$rt, 'index'])->name('roomtypes');
        Route::post('/room-types', [$rt, 'storeType'])->name('roomtypes.store');
        Route::put('/room-types/{id}', [$rt, 'updateType'])->whereNumber('id')->name('roomtypes.update');
        Route::post('/room-types/{id}/toggle', [$rt, 'toggleType'])->whereNumber('id')->name('roomtypes.toggle');
        Route::post('/room-types/{typeId}/plans', [$rt, 'storePlan'])->whereNumber('typeId')->name('rateplans.store');
        Route::put('/rate-plans/{id}', [$rt, 'updatePlan'])->whereNumber('id')->name('rateplans.update');
        Route::post('/rate-plans/{id}/toggle', [$rt, 'togglePlan'])->whereNumber('id')->name('rateplans.toggle');
        // HM-3 — demandes de réservation (voir, confirmer, refuser). Création et suivi: routes publiques plus haut.
        Route::get('/reservations', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ReservationAdminController::class, 'index'])->name('reservations');
        Route::post('/reservations/{id}/status', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ReservationAdminController::class, 'status'])->whereNumber('id')->name('reservations.status');
        // H3 — catalogue des services (room service = un Menu existant du même hôtel).
        Route::get('/services', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ServiceController::class, 'index'])->name('services');
        Route::post('/services', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ServiceController::class, 'store'])->name('services.store');
        Route::post('/services/defaults', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ServiceController::class, 'defaults'])->name('services.defaults');
        Route::put('/services/{id}', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ServiceController::class, 'update'])->whereNumber('id')->name('services.update');
        Route::post('/services/{id}/toggle', [\Modules\Tagtoa\App\Http\Controllers\Hotel\ServiceController::class, 'toggle'])->whereNumber('id')->name('services.toggle');
    });

    // DEVISES (CUR-1) — devises du commerce et taux vers la devise principale.
    Route::get('/currencies', [\Modules\Tagtoa\App\Http\Controllers\Currency\CurrencyController::class, 'index'])->name('tagtoa.currencies.index');
    Route::post('/currencies', [\Modules\Tagtoa\App\Http\Controllers\Currency\CurrencyController::class, 'store'])->name('tagtoa.currencies.store');
    Route::post('/currencies/{id}/toggle', [\Modules\Tagtoa\App\Http\Controllers\Currency\CurrencyController::class, 'toggle'])->whereNumber('id')->name('tagtoa.currencies.toggle');

    Route::prefix('business')->name('tagtoa.business.')->group(function () {
        Route::get('/', [\Modules\Tagtoa\App\Http\Controllers\Business\BusinessController::class, 'index'])->name('index');
        Route::get('/new', [\Modules\Tagtoa\App\Http\Controllers\Business\BusinessController::class, 'create'])->name('create');
        Route::post('/', [\Modules\Tagtoa\App\Http\Controllers\Business\BusinessController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [\Modules\Tagtoa\App\Http\Controllers\Business\BusinessController::class, 'edit'])->name('edit');
        Route::put('/{id}', [\Modules\Tagtoa\App\Http\Controllers\Business\BusinessController::class, 'update'])->name('update');
        Route::post('/{id}/switch', [\Modules\Tagtoa\App\Http\Controllers\Business\BusinessController::class, 'switch'])->name('switch');
    });

    // ÉQUIPE — les gens qui tiennent les caisses du commerce.
    Route::prefix('staff')->name('tagtoa.staff.')->group(function () {
        Route::get('/', [\Modules\Tagtoa\App\Http\Controllers\Staff\StaffController::class, 'index'])->name('index');
        Route::post('/', [\Modules\Tagtoa\App\Http\Controllers\Staff\StaffController::class, 'store'])->name('store');
        Route::put('/{id}', [\Modules\Tagtoa\App\Http\Controllers\Staff\StaffController::class, 'update'])->whereNumber('id')->name('update');
        Route::post('/{id}/toggle', [\Modules\Tagtoa\App\Http\Controllers\Staff\StaffController::class, 'toggle'])->whereNumber('id')->name('toggle');
        Route::delete('/{id}', [\Modules\Tagtoa\App\Http\Controllers\Staff\StaffController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

    // REVENDEUR — sa console. L'objet passe par lui ; l'identité numérique,
    // jamais : il ne voit aucun code d'activation, et c'est le commerçant qui
    // gratte et réclame son stand.
    Route::prefix('reseller')->name('tagtoa.reseller.')->group(function () {
        $rev = \Modules\Tagtoa\App\Http\Controllers\Stand\ResellerController::class;
        Route::get('/', [$rev, 'index'])->name('index');
        Route::post('/sell', [$rev, 'sell'])->middleware('throttle:60,1')->name('sell');
        Route::get('/{id}', [$rev, 'history'])->whereNumber('id')->name('history');
    });

    // ACTIVER UN PRODUIT — le premier geste quand un carton TAGTOA arrive :
    // choisir ce qu'on tient (Carte / Stand Menu / Stand Paiement / Stand
    // Liens), puis entrer son code. N'implémente rien de nouveau : achemine
    // vers StandActivator (tagtoa.stand.activate.scan) ou CardWalletService
    // (tagtoa.cards.store), tous deux inchangés.
    Route::get('/activate', [ActivationController::class, 'screen'])->name('tagtoa.activate');

    // SMART STAND — réclamer un stand, et gérer les siens.
    Route::prefix('stands')->name('tagtoa.stand.')->group(function () {
        $stand  = \Modules\Tagtoa\App\Http\Controllers\Stand\StandController::class;
        $public = \Modules\Tagtoa\App\Http\Controllers\Stand\StandPublicController::class;

        Route::get('/', [$stand, 'index'])->name('index');
        Route::put('/{id}', [$stand, 'update'])->whereNumber('id')->name('update');

        // ACTIVATION EN SÉRIE — quarante tables d'affilée, caméra ouverte.
        //
        // Le plafond est haut à dessein : une salle de cent couverts scanne
        // vite, et un marchand bloqué au milieu de son installation ne revient
        // pas la terminer. Ce n'est PAS ici que la force brute est arrêtée —
        // elle l'est par la limite de dix essais PAR STAND, qui tient quel que
        // soit le nombre de machines et de comptes de l'attaquant.
        $activation = \Modules\Tagtoa\App\Http\Controllers\Stand\StandActivationController::class;
        Route::get('/activate', [$activation, 'screen'])->name('activate');
        Route::post('/activate', [$activation, 'activate'])
            ->middleware('throttle:120,1')->name('activate.scan');

        // CESSION — quand le commerce change de main.
        //
        // Un bar se vend, un restaurant est repris par une fille. Sans ce
        // chemin, quarante stands mouraient le jour de la vente : un stand
        // activé n'est plus réclamable, et c'est VOULU — le panneau à gratter
        // a déjà été gratté, donc le rendre réclamable redonnerait le parc à
        // l'ancien propriétaire, qui a pu photographier le code.
        $transfert = \Modules\Tagtoa\App\Http\Controllers\Stand\TransferController::class;
        Route::prefix('transfers')->name('transfer.')->group(function () use ($transfert) {
            Route::get('/', [$transfert, 'index'])->name('index');
            Route::post('/', [$transfert, 'store'])->middleware('throttle:30,1')->name('store');
            Route::delete('/{id}', [$transfert, 'cancel'])->whereNumber('id')->name('cancel');

            // La saisie du code est limitée : c'est le seul endroit où un code
            // de cession se présente, donc le seul par lequel on pourrait en
            // essayer au hasard.
            Route::get('/accept', [$transfert, 'acceptForm'])->name('accept.form');
            Route::post('/accept', [$transfert, 'accept'])
                ->middleware('throttle:20,1')->name('accept');
        });

        // La réclamation exige un compte : c'est lui qui deviendra propriétaire.
        Route::get('/claim/{standId}', [$public, 'claimForm'])->name('claim.form');
        Route::post('/claim/{standId}', [$public, 'claim'])
            ->middleware('throttle:20,1')->name('claim');
    });

    // SCAN — à quel article correspond ce code, DANS ce commerce.
    //
    // Limité en débit : une douchette en rafale, ou quelqu'un qui essaierait
    // des codes au hasard pour deviner le catalogue, tapent tous les deux vite.
    // Le plafond laisse passer un inventaire normal et arrête le balayage.
    Route::post('/catalog/scan', [\Modules\Tagtoa\App\Http\Controllers\Catalog\ScanController::class, 'resolve'])
        ->middleware('throttle:240,1')->name('tagtoa.catalog.scan');

    // CODES ARTICLE — scanner une fois, reconnaître toujours. Et fabriquer une
    // étiquette pour ce qui n'a pas de code imprimé (la majorité, ici).
    Route::prefix('catalog/codes')->name('tagtoa.catalog.codes.')->group(function () {
        $codes = \Modules\Tagtoa\App\Http\Controllers\Catalog\CodeController::class;
        Route::get('/', [$codes, 'index'])->name('index');
        Route::post('/', [$codes, 'attach'])->name('attach');
        Route::post('/generate', [$codes, 'generate'])->name('generate');
        Route::delete('/{codeId}', [$codes, 'detach'])->whereNumber('codeId')->name('detach');
    });

    // INVENTAIRE — la réserve : ce qu'il reste, ce qui a bougé, chez qui on achète.
    Route::prefix('inventory')->name('tagtoa.inventory.')->group(function () {
        $inventaire = \Modules\Tagtoa\App\Http\Controllers\Inventory\InventoryController::class;
        Route::get('/', [$inventaire, 'index'])->name('index');
        Route::get('/movements', [$inventaire, 'movements'])->name('movements');
        // Tout mouvement passe par le journal : rien n'écrit le stock en direct.
        Route::post('/move', [$inventaire, 'move'])->name('move');

        Route::get('/suppliers', [$inventaire, 'suppliersIndex'])->name('suppliers');
        Route::post('/suppliers', [$inventaire, 'supplierStore'])->name('suppliers.store');
        Route::put('/suppliers/{id}', [$inventaire, 'supplierUpdate'])->whereNumber('id')->name('suppliers.update');
        // Archiver, jamais supprimer : l'historique désigne encore ce fournisseur.
        Route::post('/suppliers/{id}/toggle', [$inventaire, 'supplierToggle'])->whereNumber('id')->name('suppliers.toggle');
    });

    // POS
    Route::prefix('pos')->name('tagtoa.pos.')->group(function () {
        Route::get('/', [PosController::class, 'index'])->name('index');

        /* ── LA CAISSE SANS NUMÉRO ─────────────────────────────────────
           Chaque écran du POS exigeait un identifiant de poste dans son URL
           (`/tagtoa/pos/7/products`). Conséquence pratique : RIEN ne pouvait
           être mis au menu, puisqu'un menu ne connaît pas le numéro 7 — et
           c'est la vraie raison pour laquelle la caisse n'avait qu'une entrée
           là où elle a treize écrans.

           Depuis B-1 l'unité est le commerce, et depuis B-3 le catalogue lui
           appartient : ces écrans se rangent donc sous le commerce. Déclarées
           AVANT `/{id}/…` pour que « products » ne soit jamais pris pour un
           numéro de poste. */
        Route::get('/sell', [PosController::class, 'currentRegister'])->name('sell');
        Route::get('/products', [PosController::class, 'currentProducts'])->name('products');
        // Copie/met à jour, depuis le menu du commerce, les produits que la
        // caisse ne connaissait pas encore comme de vrais produits POS — voir
        // PosController::syncFromMenu(). Tenant-wide, pas lié à un poste.
        Route::post('/products/sync', [PosController::class, 'syncFromMenu'])->name('products.sync');
        Route::get('/reports', [PosController::class, 'currentReport'])->name('reports');

        $cat = \Modules\Tagtoa\App\Http\Controllers\Pos\CategoryController::class;
        Route::get('/categories', [$cat, 'index'])->name('categories');
        Route::post('/categories', [$cat, 'store'])->name('categories.store');
        Route::put('/categories/{id}', [$cat, 'update'])->whereNumber('id')->name('categories.update');
        Route::delete('/categories/{id}', [$cat, 'destroy'])->whereNumber('id')->name('categories.destroy');

        // Les lots et leur péremption — pas de numéro de caisse, un lot
        // appartient au commerce comme le catalogue lui-même.
        $lots = \Modules\Tagtoa\App\Http\Controllers\Pos\BatchController::class;
        Route::get('/lots', [$lots, 'index'])->name('lots');
        Route::post('/lots', [$lots, 'store'])->name('lots.store');

        $tick = \Modules\Tagtoa\App\Http\Controllers\Pos\TicketController::class;
        Route::get('/tickets', [$tick, 'index'])->name('tickets');
        Route::get('/tickets/{id}', [$tick, 'show'])->whereNumber('id')->name('ticket');

        // Le reçu par sa RÉFÉRENCE. La caisse ne connaît que celle-ci — pas
        // l'identifiant en base — et sans ce chemin son bouton « Imprimer » ne
        // pouvait qu'imprimer l'écran courant : une page A4 presque blanche,
        // avec les boutons dessus.
        Route::get('/receipt/{reference}', [$tick, 'byReference'])
            ->where('reference', '[A-Za-z0-9\-_.]{1,64}')->name('receipt');

        // Le MÊME reçu, en JSON — pour une imprimante Bluetooth. Les montants
        // sont déjà formatés par Money::format() : aucun calcul ne doit se
        // refaire dans le JavaScript qui dessine le ticket sur le papier.
        Route::get('/receipt/{reference}/data', [$tick, 'data'])
            ->where('reference', '[A-Za-z0-9\-_.]{1,64}')->name('receipt.data');

        $set = \Modules\Tagtoa\App\Http\Controllers\Pos\SettingsController::class;
        Route::get('/settings', [$set, 'index'])->name('settings');
        Route::put('/settings/{id}', [$set, 'update'])->whereNumber('id')->name('settings.update');
        Route::put('/settings/business-type', [$set, 'updateBusinessType'])->name('settings.business-type');

        $ret = \Modules\Tagtoa\App\Http\Controllers\Pos\ReturnController::class;
        Route::get('/returns', [$ret, 'index'])->name('returns');
        Route::get('/returns/{id}', [$ret, 'create'])->whereNumber('id')->name('returns.create');
        Route::post('/returns/{id}', [$ret, 'store'])->whereNumber('id')
            ->middleware('throttle:30,1')->name('returns.store');

        Route::post('/', [PosController::class, 'store'])->name('store');
        Route::get('/{id}/register', [PosController::class, 'register'])->whereNumber('id')->name('register');
        // Qui tient la caisse : ouverture et fermeture de poste par code.
        Route::post('/{id}/staff/login', [PosController::class, 'staffLogin'])
            ->middleware('throttle:10,1')->name('staff.login');
        Route::post('/{id}/staff/logout', [PosController::class, 'staffLogout'])->name('staff.logout');
        Route::post('/{id}/sale', [PosController::class, 'sale'])->name('sale');
        Route::post('/{id}/sync', [PosController::class, 'sync'])->middleware('throttle:30,1')->name('sync');
        Route::get('/{id}/report', [PosController::class, 'report'])->name('report');
        Route::get('/{id}/products', [PosController::class, 'products'])->whereNumber('id')->name('products.terminal');
        Route::post('/{id}/products', [PosController::class, 'saveProducts'])->name('products.save');
        // AJOUTER est une action à part : un article part en base tout de suite,
        // au lieu d'attendre un enregistrement global qu'on oublie — ou que PHP
        // tronque.
        Route::post('/{id}/products/add', [PosController::class, 'addProduct'])
            ->whereNumber('id')->name('products.add');
        // SCANNER POUR CRÉER : l'article est enregistré au bip, on le nomme
        // ensuite. Limité en débit — une douchette en rafale et un balayage de
        // codes au hasard tapent tous les deux vite.
        Route::post('/{id}/products/scan', [PosController::class, 'scanProduct'])
            ->whereNumber('id')->middleware('throttle:240,1')->name('products.scan');
        // Supprimer un article est une action à part : enregistrer le catalogue
        // ne supprime plus rien (le catalogue est partagé par toutes les caisses).
        Route::delete('/{id}/products/{productId}', [PosController::class, 'destroyProduct'])
            ->whereNumber(['id', 'productId'])->name('products.destroy');
        // PWA (installable + offline)
        Route::get('/sw.js', [PosController::class, 'serviceWorker'])->name('sw');
        Route::get('/icon.svg', [PosController::class, 'icon'])->name('icon');
        Route::get('/{id}/app.webmanifest', [PosController::class, 'manifest'])->name('manifest');
    });

    // BOOKING (rendez-vous)
    Route::prefix('booking')->name('tagtoa.booking.dashboard.')->group(function () {
        Route::get('/', [BookingDashboard::class, 'index'])->name('index');
        Route::get('/create', [BookingDashboard::class, 'create'])->name('create');
        Route::post('/', [BookingDashboard::class, 'store'])->name('store');
        Route::get('/{id}/edit', [BookingDashboard::class, 'edit'])->name('edit');
        Route::put('/{id}', [BookingDashboard::class, 'update'])->name('update');
        Route::delete('/{id}', [BookingDashboard::class, 'destroy'])->name('destroy');
        Route::get('/{id}/bookings', [BookingDashboard::class, 'bookings'])->name('bookings');
        Route::post('/bookings/{booking}/status', [BookingDashboard::class, 'setStatus'])->name('bookings.status');
    });

    // REVIEWS (avis clients — modération)
    Route::prefix('reviews')->name('tagtoa.reviews.')->group(function () {
        Route::get('/', [\Modules\Tagtoa\App\Http\Controllers\Review\DashboardController::class, 'index'])->name('index');
        Route::post('/{id}/status', [\Modules\Tagtoa\App\Http\Controllers\Review\DashboardController::class, 'setStatus'])->name('status');
        Route::post('/{id}/reply', [\Modules\Tagtoa\App\Http\Controllers\Review\DashboardController::class, 'reply'])->name('reply');
        Route::post('/{id}/feature', [\Modules\Tagtoa\App\Http\Controllers\Review\DashboardController::class, 'feature'])->name('feature');
        Route::delete('/{id}', [\Modules\Tagtoa\App\Http\Controllers\Review\DashboardController::class, 'destroy'])->name('destroy');
    });

    // CARTE TAGTOA (closed-loop : émission, recharge, blocage, historique)
    Route::get('/cards', [\Modules\Tagtoa\App\Http\Controllers\Card\DashboardController::class, 'index'])->name('tagtoa.cards.index');
    Route::post('/cards', [\Modules\Tagtoa\App\Http\Controllers\Card\DashboardController::class, 'store'])->name('tagtoa.cards.store');
    Route::get('/cards/{card}', [\Modules\Tagtoa\App\Http\Controllers\Card\DashboardController::class, 'show'])->name('tagtoa.cards.show');
    Route::get('/cards/{card}/print', [\Modules\Tagtoa\App\Http\Controllers\Card\DashboardController::class, 'printCard'])->name('tagtoa.cards.print');
    Route::post('/cards/{card}/topup', [\Modules\Tagtoa\App\Http\Controllers\Card\DashboardController::class, 'topUp'])->name('tagtoa.cards.topup');
    Route::post('/cards/{card}/status', [\Modules\Tagtoa\App\Http\Controllers\Card\DashboardController::class, 'setStatus'])->name('tagtoa.cards.status');

    // AUDIT (journal — lecture seule)
    Route::get('/audit', [\Modules\Tagtoa\App\Http\Controllers\Audit\DashboardController::class, 'index'])->name('tagtoa.audit.index');

    // ANALYTICS & CRM
    Route::get('/analytics', [\Modules\Tagtoa\App\Http\Controllers\Billing\AnalyticsController::class, 'index'])->name('tagtoa.analytics.index');
    Route::get('/customers', [\Modules\Tagtoa\App\Http\Controllers\Crm\CrmController::class, 'index'])->name('tagtoa.crm.index');

    // BOUTIQUE TAGTOA — le marchand commande son matériel (stands, cartes NFC).
    //
    // Le Smart Stand existait de bout en bout SAUF le début : comment un
    // restaurant obtient-il ses quarante stands ? Par WhatsApp, au jugé, sans
    // trace — et une commande passée par message se perd et n'existe dans aucun
    // chiffre.
    Route::prefix('shop')->name('tagtoa.shop.')->group(function () {
        $shop = \Modules\Tagtoa\App\Http\Controllers\Shop\ShopController::class;
        Route::get('/', [$shop, 'index'])->name('index');
        Route::post('/cart', [$shop, 'updateCart'])->name('cart');
        Route::get('/checkout', [$shop, 'checkout'])->name('checkout');
        // Limité : une commande fait partir un carton, et un envoi répété est
        // arrêté plus bas par la clé d'idempotence — pas par ce plafond.
        Route::post('/checkout', [$shop, 'store'])->middleware('throttle:20,1')->name('store');
        Route::get('/orders', [$shop, 'orders'])->name('orders');
    });

    // COMMANDES — la colonne vertébrale enfin visible. Elle existait sans écran :
    // le marchand ouvrait quatre modules pour savoir ce qu'il avait vendu.
    Route::get('/orders', [\Modules\Tagtoa\App\Http\Controllers\Order\OrderController::class, 'index'])
        ->name('tagtoa.orders.index');

    // QR & PARTAGE
    Route::get('/qr', [\Modules\Tagtoa\App\Http\Controllers\Qr\QrController::class, 'index'])->name('tagtoa.qr.index');
    Route::get('/qr/poster/{type}/{id}', [\Modules\Tagtoa\App\Http\Controllers\Qr\QrController::class, 'poster'])->name('tagtoa.qr.poster');

    // PLAN / ABONNEMENT
    Route::get('/plan', [\Modules\Tagtoa\App\Http\Controllers\Billing\PlanController::class, 'index'])->name('tagtoa.plan.index');
    Route::post('/plan/subscribe', [\Modules\Tagtoa\App\Http\Controllers\Billing\PlanController::class, 'subscribe'])->name('tagtoa.plan.subscribe');
    // Un GET direct/périmé sur l'action POST → redirige proprement vers la page plan (pas d'erreur 405/503).
    Route::get('/plan/subscribe', fn () => redirect()->route('tagtoa.plan.index'));

    // BILLING
    Route::get('/billing', [BillingController::class, 'index'])->name('tagtoa.billing.index');
    Route::put('/billing', [BillingController::class, 'update'])->name('tagtoa.billing.update');
    Route::post('/billing/settle', [BillingController::class, 'settle'])->name('tagtoa.billing.settle');
    Route::get('/billing/export', [BillingController::class, 'export'])->name('tagtoa.billing.export');

    // ESPACE DÉVELOPPEUR — clés API + documentation d'intégration.
    Route::prefix('developer')->group(function () {
        $dev = \Modules\Tagtoa\App\Http\Controllers\Developer\DashboardController::class;
        Route::get('/', [$dev, 'index'])->name('tagtoa.developer.index');
        Route::post('/keys', [$dev, 'store'])->name('tagtoa.developer.store');
        Route::post('/keys/{id}/revoke', [$dev, 'revoke'])->name('tagtoa.developer.revoke');
    });
});

// ---------- SUPER-ADMIN TAGTOA (fondateur, cross-tenant, role:super_admin) ----------
// Hors du groupe multi_tenant : la vue plateforme agrège TOUS les tenants.
Route::middleware(['auth', 'valid.user', 'role:super_admin'])->prefix('tagtoa/admin')->group(function () {
    Route::get('/', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\DashboardController::class, 'index'])->name('tagtoa.superadmin.index');
    // Édition des forfaits TAGTOA (prix + limites) — fondateur.
    Route::get('/plans', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\PlanController::class, 'index'])->name('tagtoa.superadmin.plans');
    Route::put('/plans', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\PlanController::class, 'update'])->name('tagtoa.superadmin.plans.update');
    // Crédits d'activation de cartes officielles (accorder/vendre aux revendeurs).
    Route::get('/card-credits', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\CardCreditController::class, 'index'])->name('tagtoa.superadmin.credits');
    Route::post('/card-credits', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\CardCreditController::class, 'grant'])->name('tagtoa.superadmin.credits.grant');
    // Boutique : catalogue du matériel et commandes reçues de TOUS les
    // commerces — c'est TAGTOA qui expédie.
    $boutique = \Modules\Tagtoa\App\Http\Controllers\SuperAdmin\ShopAdminController::class;
    Route::get('/shop', [$boutique, 'index'])->name('tagtoa.superadmin.shop');
    Route::post('/shop/items', [$boutique, 'storeItem'])->name('tagtoa.superadmin.shop.items');
    Route::put('/shop/items/{id}', [$boutique, 'updateItem'])->whereNumber('id')->name('tagtoa.superadmin.shop.item.update');
    Route::put('/shop/orders/{id}', [$boutique, 'updateOrder'])->whereNumber('id')->name('tagtoa.superadmin.shop.order.update');

    // Le réseau de distribution : créer les revendeurs, leur affecter des
    // cartons — c'est-à-dire des plages.
    $reseau = \Modules\Tagtoa\App\Http\Controllers\SuperAdmin\ResellerAdminController::class;
    Route::get('/resellers', [$reseau, 'index'])->name('tagtoa.superadmin.resellers');
    Route::post('/resellers', [$reseau, 'store'])->name('tagtoa.superadmin.resellers.store');
    Route::put('/resellers/{id}', [$reseau, 'update'])->whereNumber('id')->name('tagtoa.superadmin.resellers.update');
    Route::post('/resellers/{id}/allocate', [$reseau, 'allocate'])->whereNumber('id')->name('tagtoa.superadmin.resellers.allocate');

    // LE PARC DE STANDS — ce qui dort, ce qui sert, et ce qui est MUET.
    //
    // Un stand MUET est un objet VENDU dont personne n'a jamais gratté le
    // panneau : le marchand a payé et n'a jamais eu son compte. C'est la seule
    // fuite qui ne produit aucune erreur — le marchand croit que « le truc ne
    // marche pas » et le range dans un tiroir.
    $parc = \Modules\Tagtoa\App\Http\Controllers\SuperAdmin\StandAdminController::class;
    Route::get('/stands', [$parc, 'index'])->name('tagtoa.superadmin.stands');

    // L'identifiant imprimé, pas une clé de base : c'est ce que le fondateur a
    // sous les yeux quand il tient l'objet, ou au téléphone avec un revendeur.
    Route::get('/stands/{publicId}', [$parc, 'show'])
        ->where('publicId', '[A-Za-z0-9\-]{1,24}')->name('tagtoa.superadmin.stand');
    Route::put('/stands/{publicId}/physical', [$parc, 'physical'])
        ->where('publicId', '[A-Za-z0-9\-]{1,24}')->name('tagtoa.superadmin.stand.physical');
    Route::put('/stands/{publicId}/digital', [$parc, 'digital'])
        ->where('publicId', '[A-Za-z0-9\-]{1,24}')->name('tagtoa.superadmin.stand.digital');

    // La cession forcée : le pouvoir le plus dangereux de la plateforme.
    // Limité en débit, non pour arrêter une attaque — le fondateur est déjà
    // identifié — mais pour qu'un script lancé par erreur ne déplace pas un
    // parc entier avant qu'on s'en aperçoive.
    Route::put('/stands/{publicId}/force', [$parc, 'force'])
        ->where('publicId', '[A-Za-z0-9\-]{1,24}')
        ->middleware('throttle:30,1')->name('tagtoa.superadmin.stand.force');

    // État système en lecture seule (environnement, DB, cache, sécurité NFC, limites connues).
    Route::get('/status', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\StatusController::class, 'index'])->name('tagtoa.superadmin.status');
    // Passerelles de paiement : activation, frais, et qui encaisse (plateforme vs marchand).
    Route::get('/gateways', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\GatewayController::class, 'index'])->name('tagtoa.superadmin.gateways');
    Route::put('/gateways', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\GatewayController::class, 'update'])->name('tagtoa.superadmin.gateways.update');
    // Saisie des identifiants API d'un driver (chiffrés en base).
    Route::post('/gateways/{driver}/credentials', [\Modules\Tagtoa\App\Http\Controllers\SuperAdmin\GatewayController::class, 'saveCredentials'])
        ->where('driver', '[a-z0-9_]+')->name('tagtoa.superadmin.gateways.credentials');
});
