{{-- HC-1 — la boîte de conversation, commune à l'invité et à la réception.
     Entrée : $cfg (voir ChatController::show / ChatBoardController::show). Tout texte de message est posé avec
     textContent côté navigateur : jamais de HTML venu d'un message. La configuration est injectée avec les
     drapeaux JSON_HEX_* : un message contenant « </script> » ne casse pas la page. --}}
@php
    $guest = ($cfg['me'] ?? 'guest') === 'guest';
    $labels = [
        'sent' => __('envoyé'), 'read' => __('lu'), 'pending' => __('en attente'), 'failed' => __('non envoyé'),
        'offline' => __('Hors ligne — vos messages partiront dès que la connexion reviendra.'),
        'unstable' => __('Connexion instable… nouvelle tentative en cours.'),
        'queued' => __('message en attente d\'envoi'), 'queued_n' => __('messages en attente d\'envoi'),
        'hotel' => __('Réception'), 'guest' => __('Invité'), 'discard' => __('Retirer'),
        'closed' => __('Cette conversation est clôturée.'),
        'gone' => __('Cette conversation n\'est plus disponible.'),
        'login' => __('Session terminée : identifiez-vous de nouveau sur l\'écran du personnel.'),
        'full' => __('Trop de messages dans cette conversation. Contactez la réception.'),
        'empty' => $guest ? __('Écrivez votre message : la réception vous répond ici.') : __('Aucun message.'),
    ];
@endphp
<style>
    .hc-box{display:flex;flex-direction:column;gap:10px}
    .hc-list{display:flex;flex-direction:column;gap:8px;max-height:56vh;min-height:140px;overflow-y:auto;padding:4px 2px;-webkit-overflow-scrolling:touch}
    .hc-m{display:flex;flex-direction:column;max-width:86%}
    .hc-me{align-self:flex-end;align-items:flex-end}.hc-th{align-self:flex-start;align-items:flex-start}
    .hc-b{border-radius:14px;padding:9px 13px;font-size:15px;line-height:1.45;white-space:pre-wrap;overflow-wrap:anywhere}
    .hc-me .hc-b{background:var(--blk,#0A0A0A);color:#fff;border-bottom-right-radius:4px}
    .hc-th .hc-b{background:#EEF2EE;color:var(--blk,#0A0A0A);border-bottom-left-radius:4px}
    .hc-t{font-size:11.5px;color:var(--muted,#6B7280);margin-top:2px}
    .hc-t button{border:0;background:none;color:#C0392B;font-weight:700;cursor:pointer;padding:0 0 0 6px;font-size:11.5px}
    .hc-empty{color:var(--muted,#6B7280);font-size:14px;text-align:center;padding:28px 8px}
    .hc-net{background:#FFF4D6;color:#7A5B00;border-radius:10px;padding:9px 12px;font-size:13.5px}
    .hc-closed{background:#EEF2EE;border-radius:10px;padding:10px 12px;font-size:14px}
    .hc-form{display:flex;gap:8px;align-items:flex-end}
    .hc-form textarea{flex:1;border:1.5px solid var(--bd,rgba(0,0,0,.09));border-radius:12px;padding:10px;font:inherit;font-size:15px;resize:none;min-height:44px}
    .hc-send{border:0;border-radius:12px;background:var(--blk,#0A0A0A);color:#fff;padding:11px 18px;font-weight:700;font-size:14px;cursor:pointer}
    .hc-send:disabled,.hc-form textarea:disabled{opacity:.5;cursor:not-allowed}
</style>
<div class="hc-box" id="hc-box">
    <div class="hc-net" id="hc-net" hidden></div>
    <div class="hc-list" id="hc-list" role="log" aria-live="polite"></div>
    <div class="hc-closed" id="hc-closed" hidden></div>
    <form class="hc-form" id="hc-form" autocomplete="off">
        <textarea id="hc-input" rows="2" maxlength="{{ (int) $cfg['max'] }}" placeholder="{{ $guest ? __('Votre message…') : __('Votre réponse…') }}" aria-label="{{ $guest ? __('Votre message') : __('Votre réponse') }}"></textarea>
        <button class="hc-send" id="hc-send" type="submit">{{ __('Envoyer') }}</button>
    </form>
    <noscript><p class="hc-closed">{{ __('Activez JavaScript pour écrire et lire les messages ici.') }}</p></noscript>
</div>
<script>window.HC = @json($cfg + ['t' => $labels], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);</script>
<script>
@verbatim
(function () {
    var C = window.HC; if (!C) return;
    var T = C.t, me = C.me;
    var $ = function (id) { return document.getElementById(id); };
    var list = $('hc-list'), form = $('hc-form'), input = $('hc-input'), net = $('hc-net'), closedBox = $('hc-closed'), sendBtn = $('hc-send');
    var server = {}, last = 0, seen = C.seen || 0, closed = false, gone = false, needLogin = false, csrf = C.csrf;
    var flushing = false, polling = false, fails = 0, tries419 = 0, holdUntil = 0, lastActive = Date.now();
    var baseTitle = document.title, MAX_AGE = 14 * 86400000;

    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function uuid() {
        var c = window.crypto || window.msCrypto;
        if (c && c.randomUUID) return c.randomUUID();
        var b = new Uint8Array(16);
        if (c && c.getRandomValues) c.getRandomValues(b); else for (var i = 0; i < 16; i++) b[i] = Math.floor(Math.random() * 256);
        b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
        var h = Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
        return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
    }

    /* File d'envoi : les messages écrits (surtout hors ligne) restent sur l'appareil jusqu'à confirmation du serveur.
       Chaque message porte son identifiant : un renvoi ne crée jamais de doublon. */
    function valid(o) { return o && typeof o.uuid === 'string' && /^[0-9a-f-]{36}$/.test(o.uuid) && typeof o.body === 'string' && typeof o.at === 'number' && Date.now() - o.at < MAX_AGE; }
    function load() { try { var a = JSON.parse(localStorage.getItem(C.key) || '[]'); return Array.isArray(a) ? a.filter(valid) : []; } catch (e) { return []; } }
    function save() { try { if (out.length) localStorage.setItem(C.key, JSON.stringify(out)); else localStorage.removeItem(C.key); } catch (e) {} }
    var out = load();

    function addServer(m) {
        if (!m || server[m.id]) return false;
        server[m.id] = m; if (m.id > last) last = m.id;
        if (m.uuid) out = out.filter(function (o) { return o.uuid !== m.uuid; });
        return true;
    }

    function bubble(m, o) {
        var mine = m.from === me;
        var d = document.createElement('div'); d.className = 'hc-m ' + (mine ? 'hc-me' : 'hc-th');
        var b = document.createElement('div'); b.className = 'hc-b'; b.textContent = m.body; d.appendChild(b);
        var t = document.createElement('div'); t.className = 'hc-t';
        var dt = new Date(m.at || (o && o.at) || Date.now());
        var s = pad(dt.getHours()) + ':' + pad(dt.getMinutes());
        if (!mine) s = (me === 'guest' ? T.hotel : T.guest) + ' · ' + s;
        else if (o) s += ' · ' + (o.failed ? '⚠ ' + T.failed : '⏳ ' + T.pending);
        else s += ' · ' + (m.id <= seen ? '✓✓ ' + T.read : '✓ ' + T.sent);
        t.appendChild(document.createTextNode(s));
        if (o && o.failed) {
            var x = document.createElement('button'); x.type = 'button'; x.textContent = T.discard;
            x.onclick = function () { out = out.filter(function (z) { return z !== o; }); save(); render(); };
            t.appendChild(x);
        }
        d.appendChild(t);
        return d;
    }

    function render(stick) {
        var near = list.scrollHeight - list.scrollTop - list.clientHeight < 90;
        list.textContent = '';
        var ids = Object.keys(server).map(Number).sort(function (a, b) { return a - b; });
        ids.forEach(function (id) { list.appendChild(bubble(server[id], null)); });
        out.forEach(function (o) { list.appendChild(bubble({ from: me, body: o.body, at: o.at }, o)); });
        if (!ids.length && !out.length) { var e = document.createElement('div'); e.className = 'hc-empty'; e.textContent = T.empty; list.appendChild(e); }
        if (stick || near) list.scrollTop = list.scrollHeight;
    }

    function status() {
        var msg = '';
        var n = out.filter(function (o) { return !o.failed; }).length;
        if (needLogin) msg = T.login;
        else if (navigator.onLine === false) msg = T.offline;
        else if (fails >= 2) msg = T.unstable;
        net.textContent = msg; net.hidden = !msg;
    }

    function setClosed(text) {
        closed = true; input.disabled = true; sendBtn.disabled = true;
        closedBox.textContent = text || T.closed; closedBox.hidden = false;
    }
    function onGone() {
        gone = true; setClosed(T.gone);
        try { if (C.remember) localStorage.removeItem(C.remember.key); } catch (e) {}
    }

    function json(r) { return r.json().catch(function () { return {}; }).then(function (j) { return { s: r.status, j: j, r: r }; }); }

    function flush() {
        if (flushing || gone || needLogin || Date.now() < holdUntil) return Promise.resolve();
        var o = out.filter(function (x) { return !x.failed; })[0];
        if (!o) return Promise.resolve();
        if (navigator.onLine === false) { status(); return Promise.resolve(); }
        flushing = true;
        return fetch(C.sendUrl, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ body: o.body, client_uuid: o.uuid })
        }).then(json).then(function (x) {
            flushing = false;
            if (x.s === 200 && x.j.message) {
                addServer(x.j.message); save(); fails = 0; tries419 = 0; if (x.j.closed) setClosed(); render(true); status();
                return flush();
            }
            if (x.s === 419 && tries419++ < 2) { return poll().then(flush); }   // jeton périmé (appareil resté hors ligne) : on en reprend un et on renvoie
            if (x.s === 401) { needLogin = true; status(); return; }
            if (x.s === 409) { o.failed = 'closed'; save(); setClosed(); render(); return; }
            if (x.s === 404) { o.failed = 'gone'; save(); onGone(); render(); return; }
            if (x.s === 422) { o.failed = x.j.error === 'full' ? 'full' : 'invalid'; save(); if (o.failed === 'full') { closedBox.textContent = T.full; closedBox.hidden = false; } render(); return flush(); }
            if (x.s === 429) { holdUntil = Date.now() + Math.max(15, parseInt(x.r.headers.get('Retry-After') || '30', 10)) * 1000; return; }
            fails++; status();                                                  // 5xx : le message reste en attente
        }).catch(function () { flushing = false; fails++; status(); });
    }

    function poll() {
        if (polling || gone) return Promise.resolve();
        polling = true;
        return fetch(C.feedUrl + (C.feedUrl.indexOf('?') < 0 ? '?' : '&') + 'since=' + last, { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
            .then(json).then(function (x) {
                polling = false;
                if (x.s === 404) { onGone(); render(); return; }
                if (x.s === 401) { needLogin = true; status(); return; }
                if (x.s !== 200) { if (x.s !== 429) fails++; status(); return; }
                fails = 0; needLogin = false; csrf = x.j.csrf || csrf;
                if ((x.j.seen | 0) > seen) seen = x.j.seen | 0;
                var neu = false, msgs = x.j.messages || [];
                msgs.forEach(function (m) { if (addServer(m) && m.from !== me) neu = true; });
                save();
                if (neu) { lastActive = Date.now(); if (document.hidden) document.title = '● ' + baseTitle; }
                if (x.j.closed) setClosed();
                render(neu); status();
                if (msgs.length >= 100) return poll();                          // il y en a davantage : on enchaîne
            }).catch(function () { polling = false; fails++; status(); });
    }

    function delay() {
        if (closed || gone) return 0;
        var base = document.hidden ? 30000 : (navigator.onLine === false ? 15000 : (Date.now() - lastActive < 120000 ? 3000 : 10000));
        return base * Math.min(1 + fails, 8);                                   // une connexion qui échoue n'est pas martelée
    }
    function loop() {
        var d = delay(); if (!d) return;
        setTimeout(function () { poll().then(flush).then(loop, loop); }, d);
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = (input.value || '').replace(/\s+$/, '').replace(/^\s+/, '');
        if (!text || closed) return;
        if (text.length > C.max) text = text.slice(0, C.max);
        out.push({ uuid: uuid(), body: text, at: Date.now() }); save();
        input.value = ''; lastActive = Date.now(); render(true); flush(); input.focus();
    });
    input.addEventListener('keydown', function (e) {                            // Entrée envoie sur ordinateur ; sur téléphone elle va à la ligne
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && window.innerWidth > 760) { e.preventDefault(); form.dispatchEvent(new Event('submit', { cancelable: true })); }
    });
    window.addEventListener('online', function () { holdUntil = 0; fails = 0; status(); flush(); poll(); });
    window.addEventListener('offline', status);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { document.title = baseTitle; lastActive = Date.now(); poll().then(flush); } });

    (C.messages || []).forEach(addServer);
    save();
    if (C.closed) setClosed();
    try { if (C.remember && !C.closed) localStorage.setItem(C.remember.key, C.remember.url); } catch (e) {}
    if (C.sw && 'serviceWorker' in navigator) { window.addEventListener('load', function () { navigator.serviceWorker.register(C.sw, { scope: '/h/' }).catch(function () {}); }); }
    render(true); status(); flush(); loop();
})();
@endverbatim
</script>
