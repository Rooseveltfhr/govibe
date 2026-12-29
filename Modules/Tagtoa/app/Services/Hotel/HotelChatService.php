<?php

namespace Modules\Tagtoa\App\Services\Hotel;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Tagtoa\App\Models\Business\Business;
use Modules\Tagtoa\App\Models\Hotel\HotelMessage;
use Modules\Tagtoa\App\Models\Hotel\HotelRoom;
use Modules\Tagtoa\App\Models\Hotel\HotelThread;
use Modules\Tagtoa\App\Models\Staff\Staff;
use Modules\Tagtoa\App\Support\Hotel\HotelChatRules as R;
use Modules\Tagtoa\App\Support\Hotel\HotelReservationRules;

/**
 * TAGTOA HÔTEL (HC-1) — la conversation entre un invité et la réception.
 *
 * Reçoit TOUJOURS le commerce en paramètre et filtre explicitement (`allTenants()`) : le contexte
 * public n'a pas de commerce courant. L'invité n'a pas de compte : référence + secret de 128 bits
 * (jamais stocké en clair) — le même modèle que le suivi d'une demande.
 *
 * Trois propriétés que les tests tiennent :
 *  - un message envoyé deux fois (réseau coupé au mauvais moment, renvoi depuis la file hors ligne)
 *    n'existe qu'une fois : `client_uuid` unique par conversation, la réponse est la même ;
 *  - la réception ne voit et ne répond qu'aux conversations de SON hôtel et seulement si son rôle
 *    le permet (patron, gérant, réception) ; ménage et maintenance n'ont pas cet écran ;
 *  - l'invité ne voit jamais d'identité du personnel : « Réception », rien d'autre.
 */
class HotelChatService
{
    public const OK               = 'ok';
    public const NOT_FOUND        = 'not_found';
    public const ROOM_UNAVAILABLE = 'room_unavailable';
    public const INVALID          = 'invalid';       // message vide, illisible, ou identifiant d'appareil mal formé
    public const CLOSED           = 'closed';        // conversation clôturée par l'hôtel
    public const FULL             = 'full';          // plafond de messages de la conversation atteint

    /**
     * Ouvre une conversation avec un premier message. Le message est obligatoire : une conversation vide
     * ne sert qu'à encombrer la réception.
     *
     * @return array{result:string, thread:?HotelThread, secret:?string, message:?HotelMessage}
     */
    public function start(string $tenantId, int $roomId, ?string $body, ?string $uuid): array
    {
        $texte = R::cleanBody($body);
        if ($texte === null || ! R::validUuid($uuid)) {
            return $this->non(self::INVALID);
        }

        try {
            return DB::transaction(function () use ($tenantId, $roomId, $texte, $uuid) {
                $room = HotelRoom::allTenants()->where('tenant_id', $tenantId)->whereKey($roomId)
                    ->where('is_active', true)->lockForUpdate()->first();
                if (! $room || ! $this->hotelOpen($tenantId)) {
                    return $this->non(self::ROOM_UNAVAILABLE);
                }

                $secret = bin2hex(random_bytes(16));
                $thread = HotelThread::allTenants()->create([
                    'tenant_id'   => $tenantId,
                    'room_id'     => $room->id,
                    'reference'   => $this->reference(),
                    'secret_hash' => hash('sha256', $secret),
                    'status'      => 'open',
                ]);
                $message = $this->append($thread, 'guest', null, $texte, $uuid);

                return ['result' => self::OK, 'thread' => $thread->refresh(), 'secret' => $secret, 'message' => $message];
            });
        } catch (UniqueConstraintViolationException) {
            // Collision de référence (1 chance sur ~10^12) : l'invité réessaie.
            return $this->non(self::ROOM_UNAVAILABLE);
        }
    }

    /** La conversation d'un invité, SI référence ET secret concordent et que le lien n'a pas expiré. */
    public function forGuest(?string $reference, ?string $secret): ?HotelThread
    {
        if (! is_string($reference) || ! is_string($secret) || $reference === '' || $secret === ''
            || strlen($reference) > 16 || strlen($secret) > 64) {
            return null;
        }
        $thread = HotelThread::allTenants()->where('reference', $reference)->first();
        if (! $thread || ! hash_equals($thread->secret_hash, hash('sha256', $secret))) {
            return null;
        }
        $derniere = $thread->last_message_at ?? $thread->created_at;
        if ($derniere && $derniere->lt(now()->subDays(R::GUEST_DAYS))) {
            return null;
        }

        return $thread;
    }

    /** L'invité écrit. Renvoie le message (le même si l'appareil le renvoie : `duplicate`). */
    public function guestSend(?string $reference, ?string $secret, ?string $body, ?string $uuid): array
    {
        $thread = $this->forGuest($reference, $secret);
        if (! $thread) {
            return $this->non(self::NOT_FOUND);
        }
        $texte = R::cleanBody($body);
        if ($texte === null || ! R::validUuid($uuid)) {
            return $this->non(self::INVALID);
        }

        try {
            return DB::transaction(function () use ($thread, $texte, $uuid) {
                $t = HotelThread::allTenants()->where('tenant_id', $thread->tenant_id)->whereKey($thread->id)->lockForUpdate()->first();
                if (! $t) {
                    return $this->non(self::NOT_FOUND);
                }

                // Un renvoi d'un message DÉJÀ reçu répond comme au premier envoi, même si la conversation s'est
                // refermée entre-temps : l'appareil doit pouvoir marquer son message « envoyé ».
                $deja = HotelMessage::allTenants()->where('thread_id', $t->id)->where('client_uuid', $uuid)->first();
                if ($deja) {
                    return ['result' => self::OK, 'thread' => $t, 'secret' => null, 'message' => $deja, 'duplicate' => true];
                }
                if (! $t->isOpen()) {
                    return $this->non(self::CLOSED);
                }
                if ($t->guest_msg_count >= R::GUEST_MSG_MAX) {
                    return $this->non(self::FULL);
                }
                if (! $this->roomOpen($t->tenant_id, $t->room_id)) {
                    return $this->non(self::NOT_FOUND);
                }

                $m = $this->append($t, 'guest', null, $texte, $uuid);

                return ['result' => self::OK, 'thread' => $t->refresh(), 'secret' => null, 'message' => $m, 'duplicate' => false];
            });
        } catch (UniqueConstraintViolationException) {
            // Deux envois simultanés du même message : l'un a gagné, l'autre relit le sien.
            $m = HotelMessage::allTenants()->where('thread_id', $thread->id)->where('client_uuid', $uuid)->first();

            return $m
                ? ['result' => self::OK, 'thread' => $thread, 'secret' => null, 'message' => $m, 'duplicate' => true]
                : $this->non(self::NOT_FOUND);
        }
    }

    /** La réception répond. Une conversation d'un autre hôtel, ou hors du rôle de l'employé, « n'existe pas ». */
    public function staffSend(string $tenantId, int $threadId, Staff $staff, ?string $body, ?string $uuid): array
    {
        if (! $this->staffMaySee($staff, $tenantId)) {
            return $this->non(self::NOT_FOUND);
        }
        $texte = R::cleanBody($body);
        if ($texte === null || ! R::validUuid($uuid)) {
            return $this->non(self::INVALID);
        }

        try {
            return DB::transaction(function () use ($tenantId, $threadId, $staff, $texte, $uuid) {
                $t = HotelThread::allTenants()->where('tenant_id', $tenantId)->whereKey($threadId)->lockForUpdate()->first();
                if (! $t) {
                    return $this->non(self::NOT_FOUND);
                }
                $deja = HotelMessage::allTenants()->where('thread_id', $t->id)->where('client_uuid', $uuid)->first();
                if ($deja) {
                    return ['result' => self::OK, 'thread' => $t, 'secret' => null, 'message' => $deja, 'duplicate' => true];
                }
                if (! $t->isOpen()) {
                    return $this->non(self::CLOSED);
                }

                $m = $this->append($t, 'staff', $staff->id, $texte, $uuid);

                return ['result' => self::OK, 'thread' => $t->refresh(), 'secret' => null, 'message' => $m, 'duplicate' => false];
            });
        } catch (UniqueConstraintViolationException) {
            $m = HotelMessage::allTenants()->where('tenant_id', $tenantId)->where('thread_id', $threadId)->where('client_uuid', $uuid)->first();

            return $m
                ? ['result' => self::OK, 'thread' => null, 'secret' => null, 'message' => $m, 'duplicate' => true]
                : $this->non(self::NOT_FOUND);
        }
    }

    /** La réception clôture la conversation (l'invité la relit, n'y écrit plus). Idempotent. */
    public function close(string $tenantId, int $threadId, Staff $staff): array
    {
        if (! $this->staffMaySee($staff, $tenantId)) {
            return $this->non(self::NOT_FOUND);
        }

        return DB::transaction(function () use ($tenantId, $threadId, $staff) {
            $t = HotelThread::allTenants()->where('tenant_id', $tenantId)->whereKey($threadId)->lockForUpdate()->first();
            if (! $t) {
                return $this->non(self::NOT_FOUND);
            }
            $change = $t->isOpen();
            if ($change) {
                $t->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by_staff_id' => $staff->id])->save();
            }

            return ['result' => self::OK, 'thread' => $t, 'secret' => null, 'message' => null, 'changed' => $change];
        });
    }

    /**
     * Messages après le curseur `$since` (les plus anciens d'abord), et mise à jour du curseur de lecture du
     * lecteur : « lu » pour l'autre partie, et non-lus remis à zéro côté réception.
     *
     * @param  'guest'|'staff'  $viewer
     * @return \Illuminate\Support\Collection<int,HotelMessage>
     */
    public function feed(HotelThread $thread, string $viewer, int $since)
    {
        $messages = HotelMessage::allTenants()->where('tenant_id', $thread->tenant_id)->where('thread_id', $thread->id)
            ->where('id', '>', $since)->orderBy('id')->limit(R::FEED_MAX)->get();

        $this->markSeen($thread, $viewer, (int) $messages->max('id'));

        return $messages;
    }

    /** À l'ouverture de la page : les derniers messages (jusqu'à PAGE_MAX), du plus ancien au plus récent. */
    public function latest(HotelThread $thread, string $viewer)
    {
        $messages = HotelMessage::allTenants()->where('tenant_id', $thread->tenant_id)->where('thread_id', $thread->id)
            ->orderByDesc('id')->limit(R::PAGE_MAX)->get()->reverse()->values();

        $this->markSeen($thread, $viewer, (int) $messages->max('id'));

        return $messages;
    }

    /** Forme envoyée au navigateur. Jamais d'identité du personnel, jamais de `tenant_id`. */
    public function present(HotelMessage $m): array
    {
        return [
            'id'   => (int) $m->id,
            'from' => $m->sender,
            'body' => $m->body,
            'uuid' => $m->client_uuid,
            'at'   => $m->created_at?->toIso8601String(),
        ];
    }

    /**
     * Pastille et son de l'écran du personnel : conversations OUVERTES dont le dernier message d'invité n'est pas encore
     * chargé par la réception. Comme pour les demandes, seules les conversations ouvertes comptent.
     *
     * @return array{chat_latest_id:int, chat_unread:int}
     */
    public function alerts(string $tenantId, Staff $staff): array
    {
        $q = $this->queryFor($tenantId, $staff)->where('status', 'open');

        return [
            'chat_latest_id' => (int) ((clone $q)->max('last_guest_msg_id') ?? 0),
            'chat_unread'    => (clone $q)->whereColumn('last_guest_msg_id', '>', 'staff_seen_id')->count(),
        ];
    }

    /** Conversations d'un hôtel visibles par cet employé : toutes pour patron/gérant/réception, aucune sinon. */
    public function queryFor(string $tenantId, Staff $staff)
    {
        $q = HotelThread::allTenants()->where('tenant_id', $tenantId);
        if (! HotelReservationRules::staffMaySee($staff->role, $staff->hotel_team) || $staff->tenant_id !== $tenantId || ! $staff->is_active) {
            $q->whereRaw('1 = 0');
        }

        return $q;
    }

    /** Cet employé (de CET hôtel, actif) peut-il tenir la conversation avec les invités ? */
    public function staffMaySee(Staff $staff, string $tenantId): bool
    {
        return $staff->tenant_id === $tenantId && $staff->is_active
            && HotelReservationRules::staffMaySee($staff->role, $staff->hotel_team);
    }

    /**
     * Rétention : les messages des conversations inactives depuis plus de N jours sont EFFACÉS. La
     * conversation (dates, statut) reste pour les statistiques ; ce qu'un invité a écrit disparaît.
     * Rejouable sans effet.
     */
    public function purge(int $days = R::PURGE_DAYS): int
    {
        $seuil = now()->subDays(max(1, $days));
        $ids = HotelThread::allTenants()
            ->whereRaw('COALESCE(last_message_at, created_at) < ?', [$seuil])
            ->whereIn('id', HotelMessage::allTenants()->select('thread_id'))
            ->pluck('id');

        $n = 0;
        foreach ($ids->chunk(500) as $lot) {
            $n += HotelMessage::allTenants()->whereIn('thread_id', $lot)->delete();
        }

        return $n;
    }

    /* ----------------------------------------------------------------------------------------- */

    /** Écrit le message ET met à jour les curseurs de la conversation (dans la transaction de l'appelant). */
    private function append(HotelThread $t, string $sender, ?int $staffId, string $body, string $uuid): HotelMessage
    {
        $m = HotelMessage::allTenants()->create([
            'tenant_id'   => $t->tenant_id,
            'thread_id'   => $t->id,
            'sender'      => $sender,
            'staff_id'    => $staffId,
            'body'        => $body,
            'client_uuid' => $uuid,
        ]);

        // Écrire ne vaut PAS lire : un invité dont la file hors ligne se vide n'a pas forcément chargé la réponse de la réception.
        // Les curseurs de lecture ne bougent que quand l'appareil CHARGE les messages (feed/latest).
        $t->forceFill($sender === 'guest'
            ? ['last_guest_msg_id' => $m->id, 'guest_msg_count' => $t->guest_msg_count + 1, 'last_message_at' => now()]
            : ['last_staff_msg_id' => $m->id, 'last_message_at' => now()]
        )->save();

        return $m;
    }

    /** Le curseur ne recule jamais : une lecture lente arrivant après une rapide ne « dé-lit » rien. */
    private function markSeen(HotelThread $t, string $viewer, int $upTo): void
    {
        if ($upTo <= 0) {
            return;
        }
        $col = $viewer === 'staff' ? 'staff_seen_id' : 'guest_seen_id';
        HotelThread::allTenants()->where('tenant_id', $t->tenant_id)->whereKey($t->id)->where($col, '<', $upTo)->update([$col => $upTo]);
        $t->setAttribute($col, max((int) $t->getAttribute($col), $upTo));
    }

    private function hotelOpen(string $tenantId): bool
    {
        $b = Business::find($tenantId);

        return $b && $b->type === 'hotel' && $b->is_active !== false;
    }

    private function roomOpen(string $tenantId, int $roomId): bool
    {
        return $this->hotelOpen($tenantId)
            && HotelRoom::allTenants()->where('tenant_id', $tenantId)->whereKey($roomId)->where('is_active', true)->exists();
    }

    private function reference(): string
    {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
        $s = '';
        for ($i = 0; $i < 8; $i++) {
            $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return 'HC-'.$s;
    }

    private function non(string $result): array
    {
        return ['result' => $result, 'thread' => null, 'secret' => null, 'message' => null];
    }
}
