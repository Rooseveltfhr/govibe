{{-- HC-1 — la conversation de l'invité avec la réception, par référence + secret. Rien d'interne, rien d'un autre invité,
     aucune identité du personnel. Tout est échappé ({{ }}) ; aucune ressource externe. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $hotel?->name }} — {{ __('Réception') }}</title>
    <style>
        :root{--blk:#0A0A0A;--green:#2cb809;--muted:#6B7280;--bd:rgba(0,0,0,.09);--bg:#F7F8F6}
        *{box-sizing:border-box}
        body{margin:0;font-family:system-ui,sans-serif;background:var(--bg);color:var(--blk);padding:14px}
        .w{max-width:560px;margin:0 auto}
        .card{background:#fff;border:1px solid var(--bd);border-radius:16px;padding:16px;margin-bottom:12px}
        h1{font-size:18px;margin:0 0 2px}.m{color:var(--muted);font-size:13.5px;line-height:1.5;margin:0}
        .room{display:inline-block;background:var(--blk);color:#fff;border-radius:999px;padding:3px 11px;font-size:12.5px;font-weight:700;margin-top:6px}
        a{color:inherit}
    </style>
</head>
<body>
<div class="w">
    <div class="card">
        <h1>{{ $hotel?->name }}</h1>
        @if($room)<span class="room">{{ $room->label }}</span>@endif
        <p class="m" style="margin-top:8px">{{ __('Vous écrivez à la réception. Aucun compte, aucun numéro : gardez cette page, c\'est votre conversation.') }}</p>
        @if($profile && ($profile->reception_24h || $profile->reception_hours))
            <p class="m" style="margin-top:6px">{{ __('Réception') }} : @if($profile->reception_24h){{ __('ouverte 24 h/24') }}@else{{ $profile->reception_hours }}@endif</p>
        @endif
        @if($profile?->reception_phone)
            <p class="m" style="margin-top:6px">{{ __('Urgent ?') }} <a href="tel:{{ preg_replace('/[^0-9+]/', '', $profile->reception_phone) }}">{{ $profile->reception_phone }}</a></p>
        @endif
        @php $wa = \Modules\Tagtoa\App\Support\Hotel\HotelCatalog::whatsappUrl($profile?->reception_whatsapp, __('Bonjour, je suis dans la chambre :r (:h).', ['r' => $room?->label ?? '', 'h' => $hotel?->name ?? ''])); @endphp
        @if($wa)
            <p class="m" style="margin-top:6px"><a href="{{ $wa }}" target="_blank" rel="noopener noreferrer">{{ __('Préférez WhatsApp ?') }}</a> {{ __('La réception verra votre numéro.') }}</p>
        @endif
    </div>
    <div class="card">
        @include('tagtoa::hotel._chat-box', ['cfg' => $cfg])
    </div>
    @if($back)<p class="m" style="text-align:center"><a href="{{ $back }}">{{ __('Retour aux services de la chambre') }}</a></p>@endif
</div>
</body>
</html>
