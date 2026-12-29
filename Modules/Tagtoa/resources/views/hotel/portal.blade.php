{{-- H4 — la page d'une chambre : ce qu'un client voit déjà à la réception, rien de plus.
     Tout est échappé ({{ }}). Pas de script, pas de ressource externe. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $hotel->name }} — {{ $room->label }}</title>
    <style>
        :root{--blk:#0A0A0A;--green:#2cb809;--muted:#6B7280;--bd:rgba(0,0,0,.09);--bg:#F7F8F6}
        *{box-sizing:border-box}
        body{margin:0;font-family:system-ui,sans-serif;background:var(--bg);color:var(--blk);padding:18px}
        .w{max-width:520px;margin:0 auto}
        .card{background:#fff;border:1px solid var(--bd);border-radius:16px;padding:20px;margin-bottom:14px}
        h1{font-size:22px;margin:0 0 4px}h2{font-size:16px;margin:0 0 10px}
        .room{display:inline-block;background:var(--blk);color:#fff;border-radius:999px;padding:4px 12px;font-size:13px;font-weight:700}
        .m{color:var(--muted);font-size:14px;line-height:1.55}
        .svc{padding:10px 0;border-top:1px solid var(--bd)}.svc:first-of-type{border-top:0}
        .svc b{display:block}.pr{color:var(--green);font-weight:700;font-size:14px}
        .err{background:#FDECEA;color:#C0392B;border-radius:12px;padding:12px 14px;margin-bottom:14px;font-size:14px}
        .btn{display:inline-block;margin-top:8px;border:0;border-radius:10px;background:var(--blk);color:#fff;padding:9px 16px;font-weight:700;font-size:14px;cursor:pointer}
        textarea{width:100%;margin-top:8px;border:1.5px solid var(--bd);border-radius:10px;padding:10px;font:inherit;font-size:14px}
        a{color:inherit}
    </style>
</head>
<body>
<div class="w">
    @if(session('guest_error'))<div class="err">{{ session('guest_error') }}</div>@elseif($errors->any())<div class="err">{{ $errors->first() }}</div>@endif
    <div class="card">
        <h1>{{ $hotel->name }}</h1>
        <span class="room">{{ $room->label }}</span>
        @if($profile?->description)<p class="m" style="margin-top:12px">{{ $profile->description }}</p>@endif
    </div>

    @if($profile && ($profile->reception_phone || $profile->reception_email || $profile->reception_24h || $profile->reception_hours))
        <div class="card">
            <h2>{{ __('Réception') }}</h2>
            <p class="m">
                @if($profile->reception_24h){{ __('Ouverte 24 h/24') }}<br>@elseif($profile->reception_hours){{ $profile->reception_hours }}<br>@endif
                @if($profile->reception_phone)<a href="tel:{{ preg_replace('/[^0-9+]/', '', $profile->reception_phone) }}">{{ $profile->reception_phone }}</a><br>@endif
                @if($profile->reception_email){{ $profile->reception_email }}@endif
            </p>
        </div>
    @endif

    {{-- HC-1 — écrire à la réception. Sans script, le formulaire marche (l'identifiant du message est posé ici) ; avec script, on
         retrouve la conversation en cours de CET appareil (son lien n'est gardé que sur le téléphone de l'invité). --}}
    <div class="card" id="hc-card">
        <h2>{{ __('Écrire à la réception') }}</h2>
        <p class="m" id="hc-resume" style="display:none;margin-bottom:8px"><a class="btn" id="hc-resume-a" href="#" style="text-decoration:none">{{ __('Reprendre ma conversation') }}</a></p>
        <form method="POST" action="{{ route('tagtoa.hotel.chat.start', $standId) }}">
            @csrf
            <input type="hidden" name="client_uuid" value="{{ \Illuminate\Support\Str::uuid() }}">
            <input type="hidden" name="tk" value="{{ $chatToken }}">
            <textarea name="body" rows="3" maxlength="500" required placeholder="{{ __('Votre question ou votre demande…') }}"></textarea>
            <button class="btn">{{ __('Envoyer') }}</button>
        </form>
        <p class="m" style="margin-top:10px">{{ __('Vous recevez la réponse ici, sur votre téléphone : sans appel, sans compte.') }}</p>
        {{-- HC-2 — WhatsApp, en OPTION : seulement si l'hôtel a déclaré un numéro. Un simple lien (wa.me), ouvert dans l'application de l'invité. --}}
        @php $wa = \Modules\Tagtoa\App\Support\Hotel\HotelCatalog::whatsappUrl($profile?->reception_whatsapp, __('Bonjour, je suis dans la chambre :r (:h).', ['r' => $room->label, 'h' => $hotel->name])); @endphp
        @if($wa)
            <p style="margin:12px 0 0"><a class="btn" href="{{ $wa }}" target="_blank" rel="noopener noreferrer" style="text-decoration:none;background:#1FA855">{{ __('Écrire sur WhatsApp') }}</a></p>
            <p class="m" style="margin-top:6px;font-size:12.5px">{{ __('Sur WhatsApp, la réception verra votre numéro.') }}</p>
        @endif
    </div>
    <script>
    (function(){
        try {
            var u = localStorage.getItem('hc:link:' + @json($standId));
            // Seul un lien de CE site vers une conversation est repris : jamais une adresse écrite par autre chose.
            if (u && /^\/h\/chat\/HC-[A-Z0-9]{8}\/[a-f0-9]{32}$/.test(u)) {
                document.getElementById('hc-resume-a').href = u + '?s=' + encodeURIComponent(@json($standId));
                document.getElementById('hc-resume').style.display = 'block';
            }
        } catch (e) {}
    })();
    </script>

    @if($services->isNotEmpty())
        <div class="card">
            <h2>{{ __('Services') }}</h2>
            @foreach($services as $s)
                <div class="svc">
                    <b>{{ $s->nameFor(app()->getLocale()) }}</b>
                    @if($s->description)<span class="m">{{ $s->description }}</span>@endif
                    @if(isset($commande[$s->id]))
                        <a class="btn" href="{{ $commande[$s->id] }}" style="text-decoration:none">{{ __('Commander') }}</a>
                    @endif
                    @if(in_array($s->kind, $requestable, true))
                        <form method="POST" action="{{ route('tagtoa.hotel.request', $standId) }}">
                            @csrf
                            <input type="hidden" name="service_id" value="{{ $s->id }}">
                            <input type="hidden" name="tk" value="{{ $token }}">
                            <textarea name="note" rows="2" maxlength="300" placeholder="{{ __('Précision (facultatif)') }}"></textarea>
                            <button class="btn">{{ __('Demander') }}</button>
                        </form>
                    @endif
                </div>
            @endforeach
            <p class="m" style="margin-top:10px">{{ __('Aucun compte ni numéro à donner : vous recevrez un lien de suivi.') }}</p>
        </div>
    @endif

    @if($profile?->guest_info)
        <div class="card"><h2>{{ __('Infos utiles') }}</h2><p class="m" style="white-space:pre-line">{{ $profile->guest_info }}</p></div>
    @endif
</div>
</body>
</html>
