@extends('tagtoa::layouts.dashboard')
@section('title', __('Conversation'))
@section('page', __('Conversation').' — '.$hotel->name)

@section('content')
<div class="h-row">
    <h2 style="flex:1"><i class="fa-solid fa-comment-dots"></i> {{ __('Chambre') }} {{ $room?->number ?? '—' }}
        <span style="color:var(--muted);font-size:13px;font-weight:400">{{ $thread->reference }}</span></h2>
    <a class="btn btn-o btn-sm" href="{{ route('tagtoa.hotel.board.messages') }}"><i class="fa-solid fa-arrow-left"></i> {{ __('Conversations') }}</a>
    @if($thread->isOpen())
        <form method="POST" action="{{ route('tagtoa.hotel.board.thread.close', $thread->id) }}" style="display:inline"
              onsubmit="return confirm(@json(__('Clôturer cette conversation ? L\'invité pourra la relire mais plus y écrire.')))">
            @csrf<button class="btn btn-o btn-sm"><i class="fa-solid fa-check"></i> {{ __('Clôturer') }}</button>
        </form>
    @endif
</div>
<div class="card" style="max-width:640px">
    @include('tagtoa::hotel._chat-box', ['cfg' => $cfg])
</div>
@endsection
