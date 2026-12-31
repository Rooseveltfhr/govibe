@extends('voadix.portail.cadre')
@section('page', __('voadix.compte.renouveler_nom', ['nom' => $domaine->nom]))
@section('corps')
@php $m = \App\Support\Marque::courante(); @endphp
<p><a href="{{ $m->lien('portail.domaines.show', $domaine) }}">{{ $domaine->nom }}</a></p>
<h1>{{ __('voadix.compte.renouveler_nom', ['nom' => $domaine->nom]) }}</h1>
<p class="note">{{ __('voadix.compte.renouveler_texte', ['date' => $m->date($domaine->expire_le)]) }}</p>
<form class="commande" style="margin-top:2rem" method="POST" action="{{ $m->lien('portail.domaines.renouveler.post', $domaine) }}" enctype="multipart/form-data">
  @csrf
  <div>@include('voadix._paiement')</div>
  <aside class="recap">
    <h2>{{ __('voadix.votre_commande') }}</h2>
    <div class="ligne"><span>{{ __('voadix.type_renouvellement') }}</span><strong>{{ $domaine->nom }}</strong></div>
    <div class="ligne"><span>{{ __('voadix.duree') }}</span><strong>{{ __('voadix.mois_12') }}</strong></div>
    @if ($montants['taxe'] > 0)
      <div class="ligne"><span>{{ __('voadix.prix') }}</span><strong>{{ $m->prix($montants['ht'], $tarif->devise) }}</strong></div>
      <div class="ligne"><span>{{ __('voadix.taxe', ['taux' => (float) $tarif->tca_taux]) }}</span><strong>{{ $m->prix($montants['taxe'], $tarif->devise) }}</strong></div>
    @endif
    <div class="ligne total"><span>{{ __('voadix.a_payer') }}</span><strong>{{ $m->prix($montants['ttc'], $tarif->devise) }}</strong></div>
    <button class="bouton" @disabled(empty($moyens))>{{ __('voadix.compte.renouveler') }}</button>
  </aside>
</form>
@endsection
