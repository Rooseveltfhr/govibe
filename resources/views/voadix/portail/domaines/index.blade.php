@extends('voadix.portail.cadre')
@section('page', __('voadix.compte.nav_domaines'))
@section('corps')
@php $m = \App\Support\Marque::courante(); @endphp
<div class="entete" style="margin-top:0"><h1>{{ __('voadix.compte.nav_domaines') }}</h1><a class="bouton" href="{{ $m->lien('domaines.recherche') }}">{{ __('voadix.compte.domaines_ajouter') }}</a></div>
@if ($commandes->isNotEmpty())
  <h2>{{ __('voadix.compte.domaines_en_cours') }}</h2>
  <ul class="rangees" style="margin-bottom:2rem">
    @foreach ($commandes as $c)
      <li><div><strong>{{ $c->nom }}</strong><span class="note">{{ __("voadix.type_{$c->type}") }} · {{ $m->prix($c->montant_a_payer, $c->devise_paiement) }} · {{ $c->reference }}</span></div>
        <span class="etat en_cours">{{ $m->mot($c->statut_client) }}</span></li>
    @endforeach
  </ul>
@endif
<ul class="rangees">
  @forelse ($domaines as $d)
    @php $reste = $d->joursRestants(); @endphp
    <li><div><a href="{{ $m->lien('portail.domaines.show', $d) }}"><strong>{{ $d->nom }}</strong></a>
        <span class="note">{{ $d->expire_le ? __('voadix.compte.expire', ['date' => $m->date($d->expire_le)]) : __('voadix.compte.expire_inconnu') }}</span></div>
      <span class="etat {{ $d->statut === 'sorti' || $d->estExpire() ? 'termine' : ($reste !== null && $reste <= 30 ? 'en_cours' : 'actif') }}">{{ $m->mot($d->statut_libelle) }}</span></li>
  @empty
    <li class="vide">{{ __('voadix.compte.domaines_vide') }}</li>
  @endforelse
</ul>
@include('voadix.portail._pages', ['liste' => $domaines])
@endsection
