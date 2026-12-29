@extends('tagtoa::layouts.dashboard')
@section('title', __('Messages des invités'))
@section('page', __('Messages des invités').' — '.$hotel->name)

@section('content')
<div class="h-row">
    <h2 style="flex:1"><i class="fa-solid fa-comments"></i> {{ __('Messages des invités') }}
        <span class="pill {{ $alerts['chat_unread'] > 0 ? 'g' : 'n' }}">{{ $alerts['chat_unread'] }}</span></h2>
    <a class="btn btn-o btn-sm" href="{{ route('tagtoa.hotel.board') }}"><i class="fa-solid fa-arrow-left"></i> {{ __('Écran du personnel') }}</a>
</div>

@if(session('success'))<div class="card" style="border-left:4px solid var(--green,#2cb809)">{{ session('success') }}</div>@endif

@forelse($threads as $t)
    @php
        $a = $apercus->get($t->id);
        $nonLu = $t->hasUnreadForStaff();
    @endphp
    <a href="{{ route('tagtoa.hotel.board.thread', $t->id) }}" class="card" style="display:flex;gap:12px;align-items:center;text-decoration:none;color:inherit;margin-bottom:10px;{{ $nonLu ? 'border-left:4px solid var(--green,#2cb809)' : '' }}">
        <b style="font-size:22px;min-width:54px">{{ optional($rooms->get($t->room_id))->number ?? '—' }}</b>
        <span style="flex:1;min-width:0">
            <span style="display:block;{{ $nonLu ? 'font-weight:700' : '' }};overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                @if($a){{ $a->sender === 'staff' ? __('Vous') . ' : ' : '' }}{{ \Illuminate\Support\Str::limit($a->body, 90) }}@else — @endif
            </span>
            <span style="display:block;color:var(--muted);font-size:12px;margin-top:2px">{{ $t->reference }} · {{ $t->last_message_at?->format('d/m H:i') }}</span>
        </span>
        @if(! $t->isOpen())<span class="pill n">{{ __('Clôturée') }}</span>@elseif($nonLu)<span class="pill g">{{ __('Nouveau') }}</span>@endif
    </a>
@empty
    <div class="card"><div class="empty"><i class="fa-solid fa-comments"></i>{{ __('Aucune conversation pour le moment.') }}</div></div>
@endforelse

<script>
(function(){
    var dernier = {{ (int) $alerts['chat_latest_id'] }};
    function verifier(){
        fetch(@json(route('tagtoa.hotel.board.alerts')), {headers:{'Accept':'application/json'}, credentials:'same-origin'})
            .then(function(r){ return r.ok ? r.json() : null; })
            .then(function(j){
                if (j && (j.chat_latest_id || 0) > dernier) { if (window.TagtoaSound) { TagtoaSound.alerte(8); } location.reload(); }
            }).catch(function(){});
    }
    setInterval(verifier, 8000);
})();
</script>
@endsection
