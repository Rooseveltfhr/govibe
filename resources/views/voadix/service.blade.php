@extends('voadix.base')
@php
  $m = \App\Support\Marque::courante();
  $p = __("voadix.pages.$adresse");
@endphp
@section('titre', __("voadix.seo.$adresse.0").' | VOADIX')
@section('resume', __("voadix.seo.$adresse.1"))
@section('contenu')
<section class="intro"><div class="large"><h1>{{ $p['titre'] }}</h1><p>{{ $p['texte'] }}</p></div></section>
<section class="bande"><div class="large">
  <div class="points">@foreach ($p['points'] as [$titre, $texte])<div><h2 style="font-size:1.2rem">{{ $titre }}</h2><p>{{ $texte }}</p></div>@endforeach</div>
</div></section>
<section class="bande brume"><div class="large">
  @if ($plans->isNotEmpty())
    <h2>{{ __('voadix.offres') }}</h2>
    <div class="plans">
      @foreach ($plans as $plan)
        @php
          $nom = $plan->traduit('nom', $m->langue);
          $prix = array_filter(['mensuel' => $plan->prixPour('mensuel'), 'annuel' => $plan->prixPour('annuel')], fn ($v) => $v !== null);
          $periode = ['mensuel' => __('voadix.par_mois'), 'annuel' => __('voadix.par_an')];
        @endphp
        <article class="plan {{ $plan->mis_en_avant ? 'avant' : '' }}">
          @if ($plan->mis_en_avant)<span class="badge">{{ __('voadix.recommande') }}</span>@endif
          <h3>{{ $nom }}</h3>
          @if ($plan->traduit('description', $m->langue))<p class="note">{{ $plan->traduit('description', $m->langue) }}</p>@endif
          @forelse ($prix as $cycle => $montant)
            <p class="{{ $loop->first ? 'tarif' : 'note' }}">{{ $m->prix($montant, $plan->devise) }} <small>{{ $periode[$cycle] }}</small></p>
          @empty
            <p class="tarif">{{ __('voadix.sur_devis') }}</p>
          @endforelse
          @if ($prix && (float) $plan->tca_taux > 0)<p class="note">{{ __('voadix.taxe_en_plus', ['taux' => (float) $plan->tca_taux]) }}</p>@endif
          @if ($plan->essai_jours > 0)<p class="note">{{ trans_choice('voadix.essai', $plan->essai_jours) }}</p>@endif
          @if ($plan->traduit('fonctionnalites', $m->langue))
            <ul>@foreach ($plan->traduit('fonctionnalites', $m->langue) as $x)<li>{{ $x }}</li>@endforeach</ul>
          @endif
          @if ($prix)
            <a class="bouton" href="{{ $m->lien('abonnements.commande', ['plan' => $plan, 'cycle' => array_key_first($prix)]) }}">{{ __('voadix.commander') }}</a>
            @if (count($prix) > 1)<a href="{{ $m->lien('abonnements.commande', ['plan' => $plan, 'cycle' => 'annuel']) }}">{{ __('voadix.commander_an') }}</a>@endif
          @else
            <a class="bouton" href="{{ $m->whatsapp(__('voadix.devis_message', ['service' => $p['menu'].', '.$nom])) }}" target="_blank" rel="noopener">{{ __('voadix.devis_bouton') }}</a>
          @endif
        </article>
      @endforeach
    </div>
  @else
    @php $x = $bientot ? ['bientot_titre', 'bientot_texte', 'prevenir_message', 'prevenir_bouton'] : ['offres_vides_titre', 'offres_vides', 'devis_message', 'devis_bouton']; @endphp
    <h2>{{ __("voadix.$x[0]") }}</h2>
    <div class="encart"><p style="margin-top:0">{{ __("voadix.$x[1]") }}</p>
      <a class="bouton" href="{{ $m->whatsapp(__("voadix.$x[2]", ['service' => $p['menu']])) }}" target="_blank" rel="noopener">{{ __("voadix.$x[3]") }}</a></div>
  @endif
</div></section>
@if (count($voisins) > 1)
  <section class="bande"><div class="large"><h2>{{ __('voadix.voir_aussi') }}</h2><div class="voisins">
    @foreach ($voisins as $a => $s)@if ($a !== $adresse)<a href="{{ $m->lienService($s) }}">{{ __("voadix.pages.$a.menu") }}</a>@endif @endforeach
  </div></div></section>
@endif
@include('voadix._appel')
@endsection
