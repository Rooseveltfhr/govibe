@extends('portail.layout')
@section('titre', 'Facture '.$facture->reference)

@section('contenu')
@include('domaines._style')
@php $n = fn ($v) => number_format((float) $v, 2, ',', ' ').' '.$facture->devise; @endphp
<div class="pf-page dm">
  <a href="{{ route('portail.factures') }}" style="font-size:.85rem">Toutes les factures</a>
  <h1 class="pf-titre" style="margin-top:.6rem;overflow-wrap:anywhere">Facture {{ $facture->reference }}</h1>
  <p class="pf-sous">@if ($facture->estAPayer()) À régler @else {{ \App\Models\Invoice::statutsClient()[$facture->status] ?? $facture->status }} @endif
    @if ($facture->status === 'paid' && $facture->paid_at) le {{ $facture->paid_at->format('d/m/Y') }}@elseif ($facture->estAPayer()) avant le {{ $facture->due_date->format('d/m/Y') }}@endif</p>

  @if (session('succes'))<div class="pf-avis pf-avis-ok">{{ session('succes') }}</div>@endif
  @if (session('avertissement'))<div class="pf-avis pf-avis-attente">{{ session('avertissement') }}</div>@endif
  @if ($errors->any())<div class="pf-avis pf-avis-erreur" role="alert">@foreach (array_unique($errors->all()) as $e)<div>{{ $e }}</div>@endforeach</div>@endif

  <div class="pf-carte"><div class="pf-carte-corps">
    @foreach ($lignes as $l)
      <div class="dm-ligne"><span>{{ $l['texte'] }}@if ($l['quantite'] != 1) × {{ $l['quantite'] }}@endif</span><strong>{{ $n($l['total']) }}</strong></div>
    @endforeach
    @if ((float) $facture->tax_amount > 0)<div class="dm-ligne"><span>Taxe ({{ (float) $facture->tax_rate }} %)</span><strong>{{ $n($facture->tax_amount) }}</strong></div>@endif
    @if ((float) $facture->discount > 0)<div class="dm-ligne"><span>Remise</span><strong>- {{ $n($facture->discount) }}</strong></div>@endif
    <div class="dm-ligne dm-total"><span>Total</span><strong>{{ $n($facture->total) }}</strong></div>
    <p style="margin:1rem 0 0"><a href="{{ route('portail.factures.pdf', $facture->reference) }}">Télécharger le PDF</a></p>
  </div></div>

  @if ($enVerification)
    <div class="pf-avis pf-avis-attente">Votre paiement est en cours de vérification. Nous vous écrivons dès qu'il est confirmé : inutile de payer une seconde fois.</div>
  @elseif ($payable)
    @if ($dernierRefuse)<div class="pf-avis pf-avis-attente">Votre dernier paiement n'a pas abouti. Si l'argent a quitté votre compte, contactez-nous avant de recommencer.</div>@endif
    <form method="POST" action="{{ route('portail.factures.payer', $facture->reference) }}" enctype="multipart/form-data" style="margin-top:1.2rem">
      @csrf
      <div class="pf-carte"><div class="pf-carte-corps">
        @include('domaines._paiement', ['devise' => $facture->devise])
        <button type="submit" class="dm-bouton" style="margin-top:1rem" @disabled(empty($moyens))>Payer la facture</button>
      </div></div>
    </form>
  @endif
</div>
@endsection
