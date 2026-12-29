@extends('voadix.base')
@section('titre', trim($__env->yieldContent('page')).' | VOADIX')
@section('sous-menu')
@php
  $m = \App\Support\Marque::courante();
  $onglets = ['tableau-bord' => 'nav_accueil', 'services' => 'nav_services', 'domaines.index' => 'nav_domaines', 'factures' => 'nav_factures'];
  $ici = fn ($r) => request()->routeIs("voadix.*.portail.$r") || ($r === 'domaines.index' && request()->routeIs('voadix.*.portail.domaines.*')) || ($r === 'factures' && request()->routeIs('voadix.*.portail.factures.*'));
@endphp
<div class="onglets"><div class="large">
  <nav aria-label="{{ __('voadix.compte.mon_compte') }}">
    @foreach ($onglets as $r => $cle)<a href="{{ $m->lien("portail.$r") }}" @if ($ici($r)) aria-current="page" @endif>{{ __("voadix.compte.$cle") }}</a>@endforeach
  </nav>
  <form method="POST" action="{{ $m->lien('portail.deconnexion') }}">@csrf<button class="lien">{{ __('voadix.compte.sortir') }}</button></form>
</div></div>
@endsection
@section('contenu')
<section class="bande compte-page"><div class="large">
  @if (session('succes'))<div class="alerte ok" role="status">{{ session('succes') }}</div>@endif
  @if (session('avertissement'))<div class="alerte" role="alert">{{ session('avertissement') }}</div>@endif
  @if ($errors->any())<div class="alerte" role="alert">@foreach (array_unique($errors->all()) as $e)<div>{{ $e }}</div>@endforeach</div>@endif
  @yield('corps')
</div></section>
@endsection
