@extends('voadix.base')
@section('titre', __('voadix.dom_transfert').' | VOADIX')
@section('resume', __('voadix.dom_transfert_texte'))
@section('contenu')
@php $m = \App\Support\Marque::courante(); @endphp
<section class="intro"><div class="large">
  <h1>{{ __('voadix.dom_transfert') }}</h1><p>{{ __('voadix.dom_transfert_texte') }}</p>
  @if ($tarifs->isNotEmpty())
    @include('voadix.domaines._barre', ['action' => $m->lien('domaines.transfert'), 'champ' => 'nom', 'valeur' => $saisie, 'exemple' => 'yourcompany.com', 'libelle' => __('voadix.domaine'), 'bouton' => __('voadix.continuer')])
    <ul class="exts">@foreach ($tarifs as $t)<li><strong>.{{ $t->extension }}</strong> {{ $m->prix($t->montants('transfert')['ttc'], $t->devise) }}</li>@endforeach</ul>
  @endif
</div></section>
<section class="bande"><div class="large">
  @if ($tarifs->isEmpty())
    <div class="encart" style="margin-top:0"><p style="margin-top:0">{{ __('voadix.dom_ferme') }}</p><a class="bouton" href="{{ $m->whatsapp(__('voadix.devis_message', ['service' => __('voadix.dom_transfert')])) }}" target="_blank" rel="noopener">{{ __('voadix.parler') }}</a></div>
  @else
    @if ($saisie !== '')<div class="alerte" role="alert">{{ __('voadix.dom_transfert_erreur') }}</div>@endif
    <h2>{{ __('voadix.dom_avant') }}</h2>
    <ol class="etapes">@foreach (__('voadix.dom_avant_liste') as $x)<li>{{ $x }}</li>@endforeach</ol>
  @endif
</div></section>
@endsection
