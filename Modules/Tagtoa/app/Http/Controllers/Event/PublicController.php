<?php

namespace Modules\Tagtoa\App\Http\Controllers\Event;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Tagtoa\App\Exceptions\TicketRuleException;
use Modules\Tagtoa\App\Models\Event\Event;
use Modules\Tagtoa\App\Models\Event\Order;
use Modules\Tagtoa\App\Models\Event\Ticket;
use Modules\Tagtoa\App\Models\Event\WalletTxn;
use Modules\Tagtoa\App\Models\Event\Delivery;
use Modules\Tagtoa\App\Services\Billing\RevenueService;
use Modules\Tagtoa\App\Services\Event\EventNotifier;
use Modules\Tagtoa\App\Services\Event\TicketService;

/**
 * TAGTOA Event — vitrine publique, achat, commande, billet.
 */
class PublicController extends Controller
{
    public function __construct(protected TicketService $tickets, protected RevenueService $revenue)
    {
    }

    /**
     * Durée de cache des DONNÉES des pages publiques EVENT (secondes). Trafic élevé
     * (festival, vente de billets) sur un serveur à ressources limitées : un léger
     * délai de fraîcheur (disponibilité billets) est acceptable — l'achat reste
     * strictement protégé côté écriture par un verrou (TicketService::createOrder),
     * jamais de survente même si la page affichée a quelques secondes de retard.
     *
     * IMPORTANT : on cache uniquement les requêtes BD (via Cache::remember autour
     * des modèles), JAMAIS le HTML rendu. La page de vente contient un jeton CSRF
     * lié à la session du visiteur (formulaire d'achat @csrf) — mettre en cache le
     * rendu figerait le jeton du premier visiteur et ferait échouer l'achat (419)
     * de tous les visiteurs suivants pendant la fenêtre de cache. Le rendu Blade
     * reste donc frais à chaque requête (déjà compilé, coût négligeable).
     */
    private const PUBLIC_CACHE_TTL = 20;

    /** Vitrine publique : TOUS les événements publiés (annuaire découverte). */
    public function index(): View
    {
        $page = (int) request('page', 1);
        $events = \Illuminate\Support\Facades\Cache::remember(
            "tagtoa:event:index:page:$page",
            self::PUBLIC_CACHE_TTL,
            function () {
                return Event::where('is_published', true)
                    ->where(function ($q) {
                        // Masque les événements clairement terminés (fin < hier).
                        $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()->subDay());
                    })
                    ->with('activeTicketTypes')
                    ->orderByRaw('CASE WHEN starts_at IS NULL THEN 1 ELSE 0 END, starts_at ASC')
                    ->paginate(24);
            }
        );

        return view('tagtoa::event.directory', compact('events'));
    }

    public function show(string $alias): View
    {
        $event = \Illuminate\Support\Facades\Cache::remember(
            "tagtoa:event:show:$alias",
            self::PUBLIC_CACHE_TTL,
            function () use ($alias) {
                $event = Event::where('alias', $alias)->where('is_published', true)
                    ->with('activeTicketTypes')->firstOrFail();
                $event->incrementQuietly('views');

                return $event;
            }
        );

        // CUR-4 : taux hors du cache public (un changement de taux doit se voir tout de suite ; le serveur recalcule de toute façon).
        return view('tagtoa::event.show', ['event' => $event, 'taux' => $this->tickets->ratesFor($event)]);
    }

    /** Reçu public d'une transaction wallet (achat/recharge), par référence. */
    public function walletReceipt(string $reference): View
    {
        $txn = WalletTxn::where('reference', $reference)->firstOrFail();
        $event = $txn->event_id ? Event::find($txn->event_id) : null;
        $vendor = $txn->destAccount; // pour un achat : le stand

        return view('tagtoa::event.wallet-receipt', compact('txn', 'event', 'vendor'));
    }

    public function buy(Request $request, string $alias): RedirectResponse
    {
        $event = Event::where('alias', $alias)->where('is_published', true)->firstOrFail();

        $data = $request->validate([
            'buyer_name'  => ['required', 'string', 'max:120'],
            'buyer_phone' => ['nullable', 'string', 'max:40'],
            'buyer_email' => ['nullable', 'email', 'max:120'],
            'qty'         => ['required', 'array', 'max:50'],
            'qty.*'       => ['nullable', 'integer', 'min:0', 'max:50'],
            'expected_total' => ['nullable', 'numeric', 'min:0'],
        ]);

        $lines = [];
        foreach ($data['qty'] as $typeId => $qty) {
            if ((int) $qty > 0) {
                $lines[] = ['ticket_type_id' => (int) $typeId, 'qty' => (int) $qty];
            }
        }

        try {
            $order = $this->tickets->createOrder($event, $lines, [
                'name' => $data['buyer_name'], 'phone' => $data['buyer_phone'] ?? null, 'email' => $data['buyer_email'] ?? null,
                'expected_total' => $data['expected_total'] ?? null,
            ]);
        } catch (TicketRuleException $e) {
            // Uniquement les règles métier. Surtout pas \RuntimeException :
            // QueryException en hérite (via PDOException), et createOrder()
            // écrit la commande, les billets et le compteur de ventes DANS
            // ce try. Une panne de base (interblocage, collision de code
            // billet) afficherait donc la requête SQL et ses valeurs sur une
            // page PUBLIQUE — et un achat réellement planté passerait pour
            // une mauvaise quantité.
            return back()->withInput()->withErrors(['qty' => $e->getMessage()]);
        }

        if ($order->isPaid()) {
            // Commande payée dès sa création (gratuite) : aucun encaissement vérifiable → pas de commission.
            $this->revenue->record('event_order', $order->id, 'event', (float) $order->total, $event->tenant_id, $order->currency,
                RevenueService::CHANNEL_UNKNOWN);
        }

        $this->notifyBuyer($event, $order);

        return redirect()->route('tagtoa.event.order', $order->reference);
    }

    public function order(string $reference): View
    {
        $order = Order::where('reference', $reference)->with(['event.payPage', 'tickets.ticketType'])->firstOrFail();

        return view('tagtoa::event.order', ['order' => $order, 'event' => $order->event]);
    }

    /**
     * Paiement d'une commande de billets EN LIGNE par CARTE TAGTOA (closed-loop) :
     * l'acheteur saisit le code de sa carte + PIN, on débite le total exact, on
     * marque la commande payée et on émet les billets. Idempotent.
     */
    public function cardPay(Request $request, string $reference): RedirectResponse
    {
        $order = Order::where('reference', $reference)->with('event')->firstOrFail();
        $event = $order->event;

        if ($order->isPaid()) {
            return redirect()->route('tagtoa.event.order', $order->reference);
        }

        $data = $request->validate([
            'card_code' => ['nullable', 'string', 'max:40'],
            'card_uid'  => ['nullable', 'string', 'max:120'],
            'pin'       => ['nullable', 'string', 'max:6'],
        ]);
        if (empty($data['card_code']) && empty($data['card_uid'])) {
            return back()->with('error', __('Tapez la carte ou saisissez son code.'));
        }

        $svc = app(\Modules\Tagtoa\App\Services\Card\CardWalletService::class);
        $card = ! empty($data['card_uid'])
            ? $svc->resolveByUid($data['card_uid'])
            : $svc->resolveByCode((string) $data['card_code']);

        if (! $card) {
            return back()->with('error', __('Carte TAGTOA introuvable.'));
        }
        if (strtoupper((string) $card->currency) !== strtoupper((string) $order->currency)) {
            return back()->with('error', __('La devise de la carte ne correspond pas à celle de la commande.'));
        }

        $res = $svc->charge($card, (float) $order->total, $data['pin'] ?? null, [
            'tenant_id'       => $event->tenant_id,
            'context_type'    => 'event',
            'context_id'      => $order->id,
            'module'          => 'event',
            'reference'       => 'evorder-'.$order->reference,
            'skip_commission' => true, // la commission est prise sur la commande (event_order)
        ]);

        if (! $res['ok']) {
            return back()->with('error', $res['message']);
        }

        // Débit accepté → on encaisse la commande + émet les billets (idempotent).
        if (! $order->isPaid()) {
            $this->tickets->markPaid($order, 'tagtoa_card');
            $this->revenue->record('event_order', $order->id, 'event', (float) $order->total, $event->tenant_id, $order->currency, RevenueService::CHANNEL_LEDGER);
            $this->notifyBuyer($event, $order->fresh(['tickets']));
        }

        return redirect()->route('tagtoa.event.order', $order->reference)
            ->with('card_paid', __('Paiement accepté par Carte TAGTOA. Vos billets sont confirmés.'));
    }

    public function ticket(string $code): View
    {
        $ticket = Ticket::where('code', $code)->with(['event', 'ticketType'])->firstOrFail();

        return view('tagtoa::event.ticket', ['ticket' => $ticket, 'event' => $ticket->event]);
    }

    /**
     * Message de confirmation au participant après l'achat en ligne
     * (WhatsApp + e-mail, opt-in/tolérant — ne bloque jamais la commande).
     */
    protected function notifyBuyer(Event $event, Order $order): void
    {
        try {
            $url = route('tagtoa.event.order', $order->reference);
            $status = $order->isPaid()
                ? __('Vos billets sont confirmés — présentez le QR à l\'entrée.')
                : __('Finalisez le paiement pour valider vos billets.');
            $body = __('Merci :name! Commande :ref pour :event. :status Vos billets : :url', [
                'name'   => $order->buyer_name,
                'ref'    => $order->reference,
                'event'  => $event->title,
                'status' => $status,
                'url'    => $url,
            ]);

            app(EventNotifier::class)->notifyCustomer(
                $event,
                Delivery::CONTEXT_ORDER_CONFIRMATION,
                __('Vos billets').' — '.$event->title,
                $body,
                $order->buyer_email,
                $order->buyer_phone
            );
        } catch (\Throwable $e) {
            if (function_exists('report')) {
                report($e);
            }
        }
    }
}
