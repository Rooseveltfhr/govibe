@extends('portail.layout')
@section('titre', 'Renouveler '.$domaine->nom)

@section('contenu')
@include('domaines._style')
@php $n = fn ($v) => number_format((float) $v, 2, ',', ' ').' '.$tarif->devise; @endphp
<div class="pf-page dm">
  <a href="{{ route('portail.domaines.show', $domaine) }}" style="font-size:.85rem">{{ $domaine->nom }}</a>
  <h1 class="pf-titre" style="margin-top:.6rem;overflow-wrap:anywhere">Renouveler {{ $domaine->nom }}</h1>
  <p class="pf-sous">12 mois ajoutés à l'échéance actuelle du {{ $domaine->expire_le->format('d/m/Y') }}.</p>

  <form method="POST" action="{{ route('portail.domaines.renouveler.post', $domaine) }}" enctype="multipart/form-data">
    @csrf
    <div class="pf-carte"><div class="pf-carte-corps">
      <div class="dm-ligne"><span>Renouvellement, 12 mois</span><strong>{{ $n($montants['ht']) }}</strong></div>
      @if ($montants['taxe'] > 0)<div class="dm-ligne"><span>Taxe</span><strong>{{ $n($montants['taxe']) }}</strong></div>@endif
      <div class="dm-ligne dm-total"><span>À payer</span><strong>{{ $n($montants['ttc']) }}</strong></div>
    </div></div>
    <div class="pf-carte"><div class="pf-carte-corps">
      @include('domaines._paiement', ['devise' => $tarif->devise])
      <button type="submit" class="dm-bouton" style="margin-top:1rem" @disabled(empty($moyens))>Renouveler</button>
    </div></div>
  </form>
</div>
@endsection
