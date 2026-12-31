@extends('voadix.portail.cadre')
@section('page', $domaine->nom)
@section('corps')
@php $m = \App\Support\Marque::courante(); $c = fn ($cle, $v = []) => __("voadix.compte.$cle", $v); @endphp
<p><a href="{{ $m->lien('portail.domaines.index') }}">{{ $c('tous_domaines') }}</a></p>
<h1>{{ $domaine->nom }}</h1>
<p class="note">{{ $m->mot($domaine->statut_libelle) }}@if ($domaine->expire_le) · {{ $c('expire', ['date' => $m->date($domaine->expire_le)]) }}@endif</p>

@if (session('code_depart'))
  <div class="alerte ok" style="margin-top:1.5rem">{{ $c('code_depart') }} <strong class="code">{{ session('code_depart') }}</strong></div>
@endif

@if ($domaine->renouvelable() && $tarif && ! $domaine->estExpire())
  <div class="afaire" style="margin-top:1.5rem"><ul><li>
    <div>{{ $c('renouveler_pour', ['prix' => $m->prix($tarif->montants('renouvellement')['ttc'], $tarif->devise)]) }}</div>
    <a class="bouton" href="{{ $m->lien('portail.domaines.renouveler', $domaine) }}">{{ $c('renouveler') }}</a>
  </li></ul></div>
@endif

@if (! $domaine->pilotable())
  <div class="encart"><p style="margin-top:0">{{ $c('hors_ligne') }}</p>
    <a class="bouton second" href="{{ $m->whatsapp(__('voadix.devis_message', ['service' => $domaine->nom])) }}" target="_blank" rel="noopener">{{ __('voadix.ecrire') }}</a></div>
@else
  <div class="bloc reglage"><h2>{{ $c('dns') }}</h2>
    @if ($panne)
      <div class="alerte">{{ $panne }}</div>
    @else
      <ul class="rangees">
        @forelse ($dns as $r)
          <li><b class="type">{{ $r['type'] }}</b><div><strong>{{ $r['hote'] }}</strong><span class="note">{{ $r['priorite'] !== null ? $r['priorite'].' ' : '' }}{{ $r['valeur'] }}</span></div>
            <form method="POST" action="{{ $m->lien('portail.domaines.dns.supprimer', [$domaine, $r['id']]) }}" data-confirmer="{{ $c('dns_confirmer') }}">@csrf @method('DELETE')
              <button class="lien danger" aria-label="{{ $c('dns_supprimer') }} {{ $r['type'] }} {{ $r['hote'] }}">{{ $c('dns_supprimer') }}</button></form></li>
        @empty
          <li class="vide">{{ $c('dns_vide') }}</li>
        @endforelse
      </ul>
      <form method="POST" action="{{ $m->lien('portail.domaines.dns.ajouter', $domaine) }}" class="grille" style="margin-top:1.75rem">
        @csrf<input type="hidden" name="ttl" value="300">
        <div class="champ"><label for="type">{{ $c('dns_type') }}</label><select id="type" name="type">@foreach ($types as $t)<option @selected(old('type') === $t)>{{ $t }}</option>@endforeach</select></div>
        <div class="champ"><label for="hote">{{ $c('dns_nom') }}<small>{{ $c('dns_nom_aide') }}</small></label><input type="text" id="hote" name="hote" value="{{ old('hote', '@') }}" required maxlength="200" autocapitalize="none" spellcheck="false"></div>
        <div class="champ toute"><label for="valeur">{{ $c('dns_valeur') }}</label><input type="text" id="valeur" name="valeur" value="{{ old('valeur') }}" required maxlength="2000" autocapitalize="none" spellcheck="false"></div>
        <div class="champ" id="champPriorite"><label for="priorite">{{ $c('dns_priorite') }}</label><input id="priorite" name="priorite" type="number" min="0" max="65535" value="{{ old('priorite', 10) }}"></div>
        <div class="toute"><button class="bouton">{{ $c('dns_ajouter') }}</button></div>
      </form>
    @endif
  </div>

  <div class="bloc reglage"><h2>{{ $c('serveurs') }}</h2>
    <form method="POST" action="{{ $m->lien('portail.domaines.serveurs', $domaine) }}" data-confirmer="{{ $c('serveurs_confirmer') }}">@csrf
      <div class="champ"><label for="serveurs">{{ $c('serveurs') }}<small>{{ $c('serveurs_aide') }}</small></label>
        <textarea id="serveurs" name="serveurs" rows="4" spellcheck="false" autocapitalize="none">{{ old('serveurs', implode("\n", $domaine->serveurs ?? [])) }}</textarea></div>
      <button class="bouton">{{ $c('enregistrer') }}</button>
    </form>
  </div>

  <div class="bloc reglage"><h2>{{ $c('verrou') }}</h2>
    <p>{{ $c($domaine->verrouille ? 'verrou_oui' : 'verrou_non') }}</p>
    @unless ($domaine->verrouille)
      <form method="POST" action="{{ $m->lien('portail.domaines.verrouiller', $domaine) }}">@csrf<button class="bouton">{{ $c('verrouiller') }}</button></form>
    @endunless
    <details class="partir" @if ($errors->has('mot_de_passe')) open @endif><summary>{{ $c('partir') }}</summary>
      <form method="POST" action="{{ $m->lien('portail.domaines.partir', $domaine) }}">@csrf
        <div class="champ"><label for="mot_de_passe">{{ $c('mdp') }}<small>{{ $c('partir_aide') }}</small></label><input type="password" id="mot_de_passe" name="mot_de_passe" autocomplete="current-password" required></div>
        <button class="bouton second">{{ $c('partir_bouton') }}</button>
      </form></details>
  </div>
  <script>
  (function () {
    var t = document.getElementById('type'), p = document.getElementById('champPriorite');
    if (t) { var m = function () { p.hidden = t.value !== 'MX'; }; t.addEventListener('change', m); m(); }
    document.querySelectorAll('[data-confirmer]').forEach(function (f) {
      f.addEventListener('submit', function (e) { if (!confirm(f.dataset.confirmer)) e.preventDefault(); });
    });
  })();
  </script>
@endif
@endsection
