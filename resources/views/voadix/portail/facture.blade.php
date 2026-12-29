@extends('voadix.portail.cadre')
@section('page', __('voadix.compte.facture_titre', ['reference' => $facture->reference]))
@section('corps')
@php $m = \App\Support\Marque::courante(); $c = fn ($cle, $v = []) => __("voadix.compte.$cle", $v); $p = fn ($v) => $m->prix($v, $facture->devise); @endphp
<p><a href="{{ $m->lien('portail.factures') }}">{{ $c('toutes_factures') }}</a></p>
<div class="entete" style="margin-top:0"><h1>{{ $c('facture_titre', ['reference' => $facture->reference]) }}</h1>
  <a class="bouton second" href="{{ $m->lien('portail.factures.pdf', $facture->reference) }}">{{ $c('facture_pdf') }}</a></div>
<p class="note">@if ($facture->status === 'paid' && $facture->paid_at) {{ $c('facture_payee_le', ['date' => $m->date($facture->paid_at)]) }}
  @elseif ($facture->estAPayer()) {{ $c('facture_avant', ['date' => $m->date($facture->due_date)]) }}
  @elseif ($facture->status !== 'paid') {{ $c('facture_'.$facture->status) }} @endif</p>

<form class="commande" style="margin-top:2rem" method="POST" action="{{ $m->lien('portail.factures.payer', $facture->reference) }}" enctype="multipart/form-data">
  @csrf
  <div>
    @if ($enVerification)
      <div class="alerte" style="margin:0">{{ $c('facture_verification') }}</div>
    @elseif ($payable)
      @if ($dernierRefuse)<div class="alerte">{{ $c('facture_refusee') }}</div>@endif
      @include('voadix._paiement')
    @elseif ($facture->status === 'paid')
      <div class="alerte ok" style="margin:0">{{ $c('facture_merci') }}@if ($facture->payment_method) {{ $facture->payment_method }}@if ($facture->paiement) · {{ $facture->paiement->reference }}@endif @endif</div>
    @endif
  </div>
  <aside class="recap">
    <h2>{{ $c('facture_detail') }}</h2>
    @foreach ($lignes as $l)
      <div class="ligne"><span>{{ $l['texte'] }}@if ($l['quantite'] != 1) × {{ $l['quantite'] }}@endif</span><strong>{{ $p($l['total']) }}</strong></div>
    @endforeach
    @if ((float) $facture->tax_amount > 0)<div class="ligne"><span>{{ __('voadix.taxe', ['taux' => (float) $facture->tax_rate]) }}</span><strong>{{ $p($facture->tax_amount) }}</strong></div>@endif
    @if ((float) $facture->discount > 0)<div class="ligne"><span>{{ $c('facture_remise') }}</span><strong>- {{ $p($facture->discount) }}</strong></div>@endif
    <div class="ligne total"><span>{{ $c('total') }}</span><strong>{{ $p($facture->total) }}</strong></div>
    @if ($payable)<button class="bouton" @disabled(empty($moyens))>{{ $c('facture_regler') }}</button>@endif
  </aside>
</form>
@endsection
