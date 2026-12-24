@extends('voadix.portail.cadre')
@section('page', __('voadix.compte.mon_compte'))
@section('corps')
@php $m = \App\Support\Marque::courante(); @endphp
<h1>{{ __('voadix.compte.salut', ['nom' => $compte->nom]) }}</h1>
<p class="note">{{ $client->name }}@if ($client->reference_number) · {{ $client->reference_number }}@endif</p>

<div class="afaire">
  <h2>{{ __('voadix.compte.a_faire') }}</h2>
  @if ($aRegler->isEmpty() && $aRenouveler->isEmpty())
    <p>{{ __('voadix.compte.rien_a_faire') }}</p>
  @else
    <ul>
      @if ($aRegler->isNotEmpty())
        <li><div><strong>{{ __('voadix.compte.factures_dues') }}</strong><span>{{ $aRegler->map(fn ($s, $d) => $m->prix($s, $d))->implode(' + ') }}</span></div>
          <a class="bouton" href="{{ $m->lien('portail.factures') }}">{{ __('voadix.compte.voir') }}</a></li>
      @endif
      @foreach ($aRenouveler as $d)
        <li><div><strong>{{ $d->nom }}</strong><span>{{ __('voadix.compte.expire', ['date' => $m->date($d->expire_le)]) }}</span></div>
          <a class="bouton" href="{{ $m->lien('portail.domaines.renouveler', $d) }}" aria-label="{{ __('voadix.compte.renouveler_nom', ['nom' => $d->nom]) }}">{{ __('voadix.compte.renouveler') }}</a></li>
      @endforeach
    </ul>
  @endif
</div>

<div class="entete"><h2>{{ __('voadix.compte.nav_services') }}</h2>@if (count($services) > 6)<a href="{{ $m->lien('portail.services') }}">{{ __('voadix.compte.tout_voir') }}</a>@endif</div>
@include('voadix.portail._services', ['services' => array_slice($services, 0, 6)])

<div class="entete"><h2>{{ __('voadix.compte.nav_factures') }}</h2>@if ($factures->isNotEmpty())<a href="{{ $m->lien('portail.factures') }}">{{ __('voadix.compte.tout_voir') }}</a>@endif</div>
@include('voadix.portail._factures')
@endsection
