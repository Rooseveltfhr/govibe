<?php

namespace Modules\Tagtoa\App\Http\Controllers\Hotel;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Tagtoa\App\Models\Business\Business;
use Modules\Tagtoa\App\Models\Hotel\HotelProfile;
use Modules\Tagtoa\App\Models\Hotel\HotelRoom;
use Modules\Tagtoa\App\Services\Hotel\HotelChatService as Svc;
use Modules\Tagtoa\App\Services\Hotel\HotelPortalResolver;
use Modules\Tagtoa\App\Support\Hotel\HotelChatRules as R;
use Modules\Tagtoa\App\Support\Hotel\HotelPortalToken;
use Modules\Tagtoa\App\Support\Hotel\HotelRequestRules;
use Modules\Tagtoa\App\Support\Stand\StandId;

/**
 * TAGTOA HÔTEL (HC-1) — la conversation de l'invité avec la réception, depuis son téléphone.
 *
 * Route PUBLIQUE, sans compte : la conversation se retrouve par référence + secret de 128 bits (comme le
 * suivi d'une demande). Toutes les réponses « inconnue / expirée / mauvais secret » sont la MÊME 404 neutre.
 *
 * Ouvrir une conversation exige : le support valide, un jeton récent à usage unique émis avec la page de la
 * chambre, et passe par des plafonds par support et par hôtel. Écrire ensuite exige le secret, un
 * identifiant `client_uuid` généré par l'appareil (un renvoi ne crée jamais de doublon : c'est ce qui rend
 * la file hors ligne sûre) et passe par des plafonds par conversation et par hôtel.
 *
 * Les plafonds par conversation sont comptés par conversation, pas par adresse : derrière le Wi-Fi d'un hôtel
 * des dizaines d'invités partagent la même adresse, et une limite par adresse couperait tout le monde.
 */
class ChatController extends Controller
{
    public function __construct(protected HotelPortalResolver $portal, protected Svc $chat)
    {
    }

    /** Ouvre une conversation avec un premier message ; mène à la page de conversation. */
    public function start(Request $request, string $standId): Response|RedirectResponse
    {
        $ctx = $this->portal->resolve($standId);
        if ($ctx === null) {
            return $this->neutre();
        }

        $data = $request->validate([
            'body'        => ['required', 'string', 'max:1000'],
            'client_uuid' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D'],
            'tk'          => ['required', 'string', 'max:100'],
        ]);

        $retour = redirect()->route('tagtoa.hotel.portal', $ctx['stand']->public_id);

        if (! HotelPortalToken::verify($ctx['stand']->public_id, $data['tk'])
            || ! Cache::add('hotel-tk:'.hash('sha256', $data['tk']), 1, HotelRequestRules::TOKEN_TTL)) {
            return $this->entetes($retour->with('guest_error', __('Cette page a expiré. Rechargez-la puis recommencez.')));
        }

        $cleStand = 'hotel-chat-start:stand:'.$ctx['stand']->id;
        $cleHotel = 'hotel-chat-start:tenant:'.$ctx['stand']->tenant_id;
        if (RateLimiter::tooManyAttempts($cleStand, R::START_PER_STAND_HOURLY)
            || RateLimiter::tooManyAttempts($cleHotel, R::START_PER_HOTEL_HOURLY)) {
            return $this->entetes($retour->with('guest_error', __('Trop de conversations pour le moment. Contactez la réception.')));
        }

        $r = $this->chat->start($ctx['stand']->tenant_id, $ctx['room']->id, $data['body'], $data['client_uuid']);
        if ($r['result'] !== Svc::OK) {
            return $this->entetes($retour->with('guest_error', $r['result'] === Svc::INVALID
                ? __('Écrivez un message avant de l\'envoyer.')
                : __('La messagerie n\'est pas disponible. Contactez la réception.')));
        }

        RateLimiter::hit($cleStand, 3600);
        RateLimiter::hit($cleHotel, 3600);

        return $this->entetes(redirect()->route('tagtoa.hotel.chat', [$r['thread']->reference, $r['secret'], 's' => $ctx['stand']->public_id]));
    }

    /** La page de conversation. */
    public function show(Request $request, string $reference, string $secret): Response
    {
        $thread = $this->chat->forGuest($reference, $secret);
        if (! $thread) {
            return $this->neutre();
        }

        $room = HotelRoom::allTenants()->where('tenant_id', $thread->tenant_id)->whereKey($thread->room_id)->first();
        $messages = $this->chat->latest($thread, 'guest');

        // Identifiant du support, uniquement pour retrouver sa conversation en rescannant (stocké sur CET appareil).
        $s = StandId::normalizeId((string) $request->query('s'));

        return $this->entetes(response()->view('tagtoa::hotel.chat', [
            'hotel'   => Business::find($thread->tenant_id),
            'room'    => $room,
            'profile' => HotelProfile::allTenants()->where('tenant_id', $thread->tenant_id)->first(),
            'thread'  => $thread,
            'back'    => StandId::isValidId($s) ? route('tagtoa.hotel.portal', $s) : null,
            'cfg'     => [
                'me'       => 'guest',
                'key'      => 'hc:out:'.$thread->reference,
                'feedUrl'  => route('tagtoa.hotel.chat.feed', [$thread->reference, $secret]),
                'sendUrl'  => route('tagtoa.hotel.chat.send', [$thread->reference, $secret]),
                'csrf'     => csrf_token(),
                'closed'   => ! $thread->isOpen(),
                'seen'     => (int) $thread->staff_seen_id,
                'messages' => $messages->map(fn ($m) => $this->chat->present($m))->all(),
                'remember' => StandId::isValidId($s) ? ['key' => 'hc:link:'.$s, 'url' => route('tagtoa.hotel.chat', [$thread->reference, $secret], false)] : null,
                'sw'       => route('tagtoa.hotel.chat.sw', [], false),
                'max'      => R::BODY_MAX,
            ],
        ]));
    }

    /** Messages après `?since=` (JSON). Sert aussi à rafraîchir le jeton CSRF d'un appareil resté hors ligne. */
    public function feed(Request $request, string $reference, string $secret): JsonResponse
    {
        $thread = $this->chat->forGuest($reference, $secret);
        if (! $thread) {
            return $this->gone();
        }
        $cle = 'hotel-chat-feed:'.$thread->id;
        if (RateLimiter::tooManyAttempts($cle, 90)) {
            return $this->slow(RateLimiter::availableIn($cle));
        }
        RateLimiter::hit($cle, 60);

        $messages = $this->chat->feed($thread, 'guest', R::cursor($request->query('since')));

        return $this->json([
            'messages' => $messages->map(fn ($m) => $this->chat->present($m))->all(),
            'seen'     => (int) $thread->staff_seen_id,
            'closed'   => ! $thread->isOpen(),
            'csrf'     => csrf_token(),
        ]);
    }

    /** L'invité écrit. Renvoyer le même `client_uuid` rend le même message. */
    public function send(Request $request, string $reference, string $secret): JsonResponse
    {
        $thread = $this->chat->forGuest($reference, $secret);
        if (! $thread) {
            return $this->gone();
        }
        $data = $request->validate([
            'body'        => ['required', 'string', 'max:1000'],
            'client_uuid' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D'],
        ]);

        $cleConv = 'hotel-chat-msg:thread:'.$thread->id;
        $cleHotel = 'hotel-chat-msg:tenant:'.$thread->tenant_id;
        if (RateLimiter::tooManyAttempts($cleConv, R::MSG_PER_THREAD_HOURLY) || RateLimiter::tooManyAttempts($cleHotel, R::MSG_PER_HOTEL_HOURLY)) {
            return $this->slow(max(RateLimiter::availableIn($cleConv), 30));
        }

        $r = $this->chat->guestSend($reference, $secret, $data['body'], $data['client_uuid']);

        return match ($r['result']) {
            Svc::OK => tap($this->json(['message' => $this->chat->present($r['message']), 'closed' => ! $r['thread']->isOpen()]), function () use ($r, $cleConv, $cleHotel) {
                if (! ($r['duplicate'] ?? false)) {   // un renvoi du même message ne consomme pas le plafond
                    RateLimiter::hit($cleConv, 3600);
                    RateLimiter::hit($cleHotel, 3600);
                }
            }),
            Svc::CLOSED  => $this->json(['error' => 'closed'], 409),
            Svc::FULL    => $this->json(['error' => 'full'], 422),
            Svc::INVALID => $this->json(['error' => 'invalid'], 422),
            default      => $this->gone(),
        };
    }

    /**
     * Le service worker de la messagerie. Il ne met en cache QUE la page de conversation (réseau d'abord, puis la
     * copie si la connexion est tombée) : l'invité rouvre sa conversation et voit ses messages sans réseau. Une
     * conversation devenue introuvable (404) est retirée du cache. Rien d'autre n'est intercepté — surtout pas
     * un envoi (POST) ni la lecture des nouveaux messages.
     */
    public function serviceWorker(): Response
    {
        $js = <<<'JS'
const CACHE = 'tagtoa-hotel-chat-v1';
const PAGE = /^\/h\/chat\/HC-[A-Z0-9]{8}\/[a-f0-9]{32}$/;
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => {
    e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', (e) => {
    const req = e.request;
    if (req.method !== 'GET' || req.mode !== 'navigate') return;
    const u = new URL(req.url);
    if (u.origin !== self.location.origin || !PAGE.test(u.pathname)) return;
    const key = u.origin + u.pathname;
    e.respondWith(
        fetch(req).then(res => {
            const c = res.clone();
            caches.open(CACHE).then(ca => res.status === 200 ? ca.put(key, c) : ca.delete(key));
            return res;
        }).catch(() => caches.match(key).then(hit => hit || Response.error()))
    );
});
JS;

        return response($js, 200, [
            'Content-Type'           => 'application/javascript; charset=utf-8',
            'Service-Worker-Allowed' => '/h/',
            'Cache-Control'          => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store, private')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function gone(): JsonResponse
    {
        return $this->json(['error' => 'gone'], 404);
    }

    private function slow(int $seconds): JsonResponse
    {
        return $this->json(['error' => 'slow'], 429)->header('Retry-After', (string) max(1, $seconds));
    }

    private function neutre(): Response
    {
        return $this->entetes(response()->view('tagtoa::hotel.portal-unavailable', [], 404));
    }

    /** Page de séjour d'un client : jamais mise en cache par le navigateur, jamais indexée, aucune référence sortante. */
    private function entetes(Response|RedirectResponse $r): Response|RedirectResponse
    {
        return $r->header('Cache-Control', 'no-store, private')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
