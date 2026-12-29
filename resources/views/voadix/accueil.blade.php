@extends('voadix.base')
@section('titre', __('voadix.seo.home.0').' | VOADIX')
@section('resume', __('voadix.seo.home.1'))
@section('contenu')
@php
  $m = \App\Support\Marque::courante();
  $catalogue = \App\Models\Plan::catalogue();
  $etat = fn ($s) => in_array($s, $ouverts, true) ? 'plein' : (($catalogue[$s]['bientot'] ?? false) ? 'pointe' : '');
  $libelles = ['plein' => 'en_ligne', '' => 'sur_devis', 'pointe' => 'bientot'];
  $etats = collect(config('voadix.familles'))->collapse()->map($etat)->unique();
@endphp
<section class="hero"><div class="large">
  <div>
    <h1>{{ __('voadix.slogan') }}</h1>
    <p>{{ __('voadix.accueil_texte') }}</p>
    <div class="actions">
      <a class="bouton" href="#services">{{ __('voadix.choisir') }}</a>
      <a class="bouton second" href="{{ $m->whatsapp(__('voadix.bonjour')) }}" target="_blank" rel="noopener">{{ __('voadix.parler') }}</a>
    </div>
  </div>
  <ul class="baie" id="services">
    @foreach (config('voadix.familles') as $f => $services)
      <li><h2>{{ __("voadix.familles.$f") }}</h2><ul>
        @foreach ($services as $a => $s)
          <li><a href="{{ $m->lienService($s) }}"><i class="voyant {{ $etat($s) }}" role="img" aria-label="{{ __('voadix.'.$libelles[$etat($s)]) }}"></i>{{ __("voadix.pages.$a.menu") }}</a></li>
        @endforeach
      </ul></li>
    @endforeach
    <li class="legende" style="background:none" aria-hidden="true">
      @foreach ($libelles as $classe => $cle)
        @if ($etats->contains($classe))<span><i class="voyant {{ $classe }}"></i>{{ __("voadix.$cle") }}</span>@endif
      @endforeach
    </li>
  </ul>
</div></section>

<section class="bande"><div class="large">
  <h2>{{ __('voadix.comment_titre') }}</h2>
  <ol class="etapes">
    @foreach (__('voadix.comment') as [$titre, $texte])<li><h3>{{ $titre }}</h3><p>{{ $texte }}</p></li>@endforeach
  </ol>
  @if ($moyens->isNotEmpty())
    <h3 style="margin-top:2.75rem">{{ __('voadix.moyens_titre') }}</h3>
    <ul class="moyens">@foreach ($moyens as $nom)<li>{{ $nom }}</li>@endforeach</ul>
  @endif
</div></section>
@include('voadix._appel')
@endsection
