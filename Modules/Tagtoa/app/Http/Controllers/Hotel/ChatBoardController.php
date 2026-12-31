<?php

namespace Modules\Tagtoa\App\Http\Controllers\Hotel;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Modules\Tagtoa\App\Models\Business\Business;
use Modules\Tagtoa\App\Models\Hotel\HotelMessage;
use Modules\Tagtoa\App\Models\Hotel\HotelRoom;
use Modules\Tagtoa\App\Models\Staff\Staff;
use Modules\Tagtoa\App\Services\Audit\AuditService;
use Modules\Tagtoa\App\Services\Hotel\HotelChatService as Svc;
use Modules\Tagtoa\App\Services\Staff\StaffService;
use Modules\Tagtoa\App\Support\Hotel\HotelChatRules as R;
use Modules\Tagtoa\App\Support\Tenant;

/**
 * TAGTOA HÔTEL (HC-1) — la messagerie côté RÉCEPTION, dans l'écran du personnel (H6).
 *
 * Même principe que l'écran des demandes : une tablette de l'hôtel reste connectée au compte, l'employé s'identifie
 * par son code. Seuls patron, gérant et réception tiennent la conversation avec les invités ; ménage et maintenance
 * n'ont pas cet écran (404 : il « n'existe pas » pour eux). Le contrôle est côté serveur (HotelChatService), pas
 * seulement dans l'affichage. Une conversation d'un autre hôtel n'existe pas non plus.
 */
class ChatBoardController extends Controller
{
    public function __construct(protected StaffService $staff, protected Svc $chat)
    {
    }

    /** Les conversations ouvertes (non lues d'abord), puis les clôturées récentes. */
    public function index(): View|RedirectResponse
    {
        if (($ctx = $this->contexte()) instanceof RedirectResponse) {
            return $ctx;
        }
        [$hotel, $me] = $ctx;

        $q = $this->chat->queryFor($hotel->id, $me);
        $threads = (clone $q)->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByDesc('last_message_at')->orderByDesc('id')->limit(R::BOARD_MAX)->get();

        // Aperçu : le dernier message de chaque conversation, en UNE requête.
        $dernierIds = $threads->map(fn ($t) => max($t->last_guest_msg_id, $t->last_staff_msg_id))->filter()->all();
        $apercus = $dernierIds ? HotelMessage::allTenants()->where('tenant_id', $hotel->id)->whereIn('id', $dernierIds)->get()->keyBy('thread_id') : collect();

        return view('tagtoa::hotel.board-messages', [
            'hotel'    => $hotel,
            'me'       => $me,
            'threads'  => $threads,
            'apercus'  => $apercus,
            'rooms'    => HotelRoom::allTenants()->where('tenant_id', $hotel->id)->whereIn('id', $threads->pluck('room_id')->unique())->get()->keyBy('id'),
            'alerts'   => $this->chat->alerts($hotel->id, $me),
        ]);
    }

    public function show(int $id): View|RedirectResponse
    {
        if (($ctx = $this->contexte()) instanceof RedirectResponse) {
            return $ctx;
        }
        [$hotel, $me] = $ctx;

        $thread = $this->chat->queryFor($hotel->id, $me)->whereKey($id)->first();
        abort_unless($thread, 404);

        $messages = $this->chat->latest($thread, 'staff');
        $room = HotelRoom::allTenants()->where('tenant_id', $hotel->id)->whereKey($thread->room_id)->first();

        return view('tagtoa::hotel.board-thread', [
            'hotel'  => $hotel,
            'me'     => $me,
            'thread' => $thread,
            'room'   => $room,
            'cfg'    => [
                'me'       => 'staff',
                'key'      => 'hc:staff-out:'.$thread->id,
                'feedUrl'  => route('tagtoa.hotel.board.thread.feed', $thread->id),
                'sendUrl'  => route('tagtoa.hotel.board.thread.reply', $thread->id),
                'csrf'     => csrf_token(),
                'closed'   => ! $thread->isOpen(),
                'seen'     => (int) $thread->guest_seen_id,
                'messages' => $messages->map(fn ($m) => $this->chat->present($m))->all(),
                'remember' => null,
                'sw'       => null,
                'max'      => R::BODY_MAX,
            ],
        ]);
    }

    public function feed(Request $request, int $id): JsonResponse
    {
        [$hotel, $me] = $this->contexteJson();
        $thread = $this->chat->queryFor($hotel->id, $me)->whereKey($id)->first();
        abort_unless($thread, 404);

        $messages = $this->chat->feed($thread, 'staff', R::cursor($request->query('since')));

        return $this->json([
            'messages' => $messages->map(fn ($m) => $this->chat->present($m))->all(),
            'seen'     => (int) $thread->guest_seen_id,
            'closed'   => ! $thread->isOpen(),
            'csrf'     => csrf_token(),
        ]);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        [$hotel, $me] = $this->contexteJson();
        $data = $request->validate([
            'body'        => ['required', 'string', 'max:1000'],
            'client_uuid' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D'],
        ]);

        // Garde-fou contre un écran emballé (boucle de renvoi) : 240 réponses par heure et par employé.
        $cle = 'hotel-chat-reply:'.$me->id;
        if (RateLimiter::tooManyAttempts($cle, 240)) {
            return $this->json(['error' => 'slow'], 429)->header('Retry-After', (string) max(1, RateLimiter::availableIn($cle)));
        }

        $r = $this->chat->staffSend($hotel->id, $id, $me, $data['body'], $data['client_uuid']);

        return match ($r['result']) {
            Svc::OK => tap($this->json(['message' => $this->chat->present($r['message']), 'closed' => false]), function () use ($r, $cle) {
                if (! ($r['duplicate'] ?? false)) {
                    RateLimiter::hit($cle, 3600);
                }
            }),
            Svc::CLOSED  => $this->json(['error' => 'closed'], 409),
            Svc::INVALID => $this->json(['error' => 'invalid'], 422),
            default      => abort(404),
        };
    }

    public function close(int $id): RedirectResponse
    {
        if (($ctx = $this->contexte()) instanceof RedirectResponse) {
            return $ctx;
        }
        [$hotel, $me] = $ctx;

        $r = $this->chat->close($hotel->id, $id, $me);
        abort_if($r['result'] === Svc::NOT_FOUND, 404);

        if ($r['changed'] ?? false) {
            app(AuditService::class)->log('hotel.chat.close', $r['thread'], $r['thread']->reference.' · '.$me->name);
        }

        return redirect()->route('tagtoa.hotel.board.messages')->with('success', __('Conversation clôturée.'));
    }

    /** @return array{0:Business,1:Staff}|RedirectResponse */
    private function contexte(): array|RedirectResponse
    {
        $hotel = $this->hotel();
        if (! $hotel) {
            return redirect()->route('tagtoa.hub')->with('error', __('Cette section est réservée aux hôtels. Choisissez le type « Hôtel » dans votre commerce.'));
        }
        $me = $this->staff->forHotel($hotel->id);
        if (! $me) {
            return redirect()->route('tagtoa.hotel.board');   // session employé fermée : retour au code
        }
        abort_unless($this->chat->staffMaySee($me, $hotel->id), 404);

        return [$hotel, $me];
    }

    /** Pour les appels JSON : pas de redirection, une réponse que le navigateur sait lire (401 = reconnectez-vous). */
    private function contexteJson(): array
    {
        $hotel = $this->hotel();
        abort_unless($hotel, 404);
        $me = $this->staff->forHotel($hotel->id);
        if (! $me) {
            abort(response()->json(['error' => 'login'], 401)->header('Cache-Control', 'no-store, private'));
        }
        abort_unless($this->chat->staffMaySee($me, $hotel->id), 404);

        return [$hotel, $me];
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store, private');
    }

    private function hotel(): ?Business
    {
        $b = Business::where('account_id', Tenant::account())->whereKey(Tenant::id())->first();

        return $b && $b->type === 'hotel' ? $b : null;
    }
}
