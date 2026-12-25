@extends('voadix.base')
@section('titre', __('voadix.pages.domains.menu').' | VOADIX')
@section('resume', __('voadix.dom_titre').'. '.__('voadix.dom_texte'))
@section('contenu')
@php $m = \App\Support\Marque::courante(); @endphp
<section class="intro"><div class="large">
  <h1>{{ __('voadix.dom_titre') }}</h1><p>{{ __('voadix.dom_texte') }}</p>
  @if ($tarifs->isNotEmpty())
    @include('voadix.domaines._barre', ['action' => $m->lien('domaines.recherche'), 'champ' => 'q', 'valeur' => $q, 'exemple' => __('voadix.dom_champ'), 'libelle' => __('voadix.dom_champ'), 'bouton' => __('voadix.dom_chercher')])
    <ul class="exts">@foreach ($tarifs->take(8) as $t)<li><strong>.{{ $t->extension }}</strong> {{ __('voadix.dom_12mois', ['prix' => $m->prix($t->montants('enregistrement')['ttc'], $t->devise)]) }}</li>@endforeach</ul>
  @endif
</div></section>
<section class="bande"><div class="large">
  @if ($errors->any())<div class="alerte" role="alert">{{ $errors->first() }}</div>@endif
  @if ($tarifs->isEmpty())
    <div class="encart" style="margin-top:0"><p style="margin-top:0">{{ __('voadix.dom_ferme') }}</p><a class="bouton" href="{{ $m->whatsapp(__('voadix.devis_message', ['service' => __('voadix.pages.domains.menu')])) }}" target="_blank" rel="noopener">{{ __('voadix.parler') }}</a></div>
  @elseif ($recherche)
    @if ($recherche['erreur'])<div class="alerte" role="alert">{{ $recherche['erreur'] }}</div>@endif
    <ul class="resultats">
      @foreach ($recherche['resultats'] as $r)
        @php $t = $r['tarif']; $ttc = $t->montants('enregistrement')['ttc']; @endphp
        <li class="{{ $r['disponible'] ? '' : 'pris' }}">
          <div class="nom"><strong>{{ $r['nom'] }}</strong><br><span class="note">{{ __('voadix.'.(! $r['disponible'] ? 'dom_pris' : ($t->registraire->estManuel() ? 'dom_confirmer' : 'dom_disponible'))) }}</span></div>
          @if ($r['disponible'])
            <div class="droite"><b>{{ __('voadix.dom_12mois', ['prix' => $m->prix($ttc, $t->devise)]) }}</b><br><span class="note">{{ __('voadix.dom_renouvellement', ['prix' => $m->prix($t->montants('renouvellement')['ttc'], $t->devise)]) }}</span></div>
            <a class="bouton" href="{{ $m->lien('domaines.commande', ['nom' => $r['nom']]) }}">{{ __('voadix.commander') }}</a>
          @elseif ($t->transfertPossible())
            <a href="{{ $m->lien('domaines.commande', ['nom' => $r['nom'], 'type' => 'transfert']) }}">{{ __('voadix.dom_transferer') }}</a>
          @endif
        </li>
      @endforeach
    </ul>
  @else
    <a href="{{ $m->lien('domaines.transfert') }}">{{ __('voadix.dom_transfert') }}</a>
  @endif
</div></section>
@endsection
