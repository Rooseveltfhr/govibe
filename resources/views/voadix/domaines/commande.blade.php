@extends('voadix.base')
@section('titre', $nom.' | VOADIX')
@section('contenu')
@php
  $m = \App\Support\Marque::courante();
  $champs = [
      ['prenom', __('voadix.prenom'), 'given-name', true, null],
      ['nom_famille', __('voadix.nom_famille'), 'family-name', true, null],
      ['organisation', __('voadix.organisation'), 'organization', false, null],
      ['email', __('voadix.email'), 'email', true, __('voadix.email_dom_aide')],
      ['telephone', __('voadix.telephone'), 'tel', true, __('voadix.telephone_aide')],
      ['adresse', __('voadix.adresse'), 'street-address', true, null],
      ['ville', __('voadix.ville'), 'address-level2', true, null],
      ['region', __('voadix.region'), 'address-level1', true, null],
      ['code_postal', __('voadix.code_postal'), 'postal-code', true, __('voadix.code_postal_aide')],
  ];
  $pays = collect(config('domaines.pays'))
      ->map(fn ($nom, $code) => class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, $m->langue) : $nom)->sort();
@endphp
<section class="intro" style="padding-block:2rem"><div class="large">
  <a href="{{ $m->lien('domaines.recherche', ['q' => $nom]) }}">{{ __('voadix.retour_recherche') }}</a>
  <h1 style="max-width:none;margin-top:.6rem">{{ $nom }}</h1><p>{{ __($type === 'transfert' ? 'voadix.dom_transf_12' : 'voadix.dom_enreg_12') }}</p>
</div></section>
<section class="bande" style="padding-top:2rem"><form class="large commande" method="POST" action="{{ $m->lien('domaines.store') }}" enctype="multipart/form-data">
  @csrf
  <input type="hidden" name="nom" value="{{ $nom }}"><input type="hidden" name="type" value="{{ $type }}">
  <div>
    @if ($errors->any())<div class="alerte" role="alert">{{ $errors->first('nom') ?: __('voadix.erreur_form') }}</div>@endif
    @if ($type === 'transfert')
      <div class="bloc"><h2>{{ __('voadix.code_titre') }}</h2><div class="champ" style="margin-top:1rem">
        <label for="code_transfert">{{ __('voadix.code') }}<small>{{ __('voadix.code_aide') }}</small></label>
        <input type="text" id="code_transfert" name="code_transfert" required maxlength="255" autocomplete="off" spellcheck="false">
        @error('code_transfert')<p class="erreur">{{ $message }}</p>@enderror
      </div></div>
    @endif
    <div class="bloc"><h2>{{ __('voadix.titulaire') }}</h2><p class="note">{{ __('voadix.titulaire_aide') }}</p>
      <div class="grille">
        <div class="champ toute"><label for="pays">{{ __('voadix.pays') }}</label>
          <select id="pays" name="pays" autocomplete="country" required><option value="">{{ __('voadix.choisir_pays') }}</option>
            @foreach ($pays as $code => $libelle)<option value="{{ $code }}" @selected(old('pays') === $code)>{{ $libelle }}</option>@endforeach
          </select>@error('pays')<p class="erreur">{{ $message }}</p>@enderror</div>
        @foreach ($champs as $c)@include('voadix._champ', ['champ' => $c, 'toute' => in_array($c[0], ['organisation', 'adresse'])])@endforeach
      </div>
    </div>
    @include('voadix._paiement')
  </div>
  <aside class="recap">
    <h2>{{ __('voadix.votre_commande') }}</h2>
    <div class="ligne"><span>{{ __('voadix.type_'.$type) }}</span><strong>{{ $nom }}</strong></div>
    <div class="ligne"><span>{{ __('voadix.duree') }}</span><strong>{{ __('voadix.mois_12') }}</strong></div>
    <div class="ligne"><span>{{ __('voadix.prix') }}</span><strong>{{ $m->prix($montants['ht'], $tarif->devise) }}</strong></div>
    @if ($montants['taxe'] > 0)<div class="ligne"><span>{{ __('voadix.taxe', ['taux' => (float) $tarif->tca_taux]) }}</span><strong>{{ $m->prix($montants['taxe'], $tarif->devise) }}</strong></div>@endif
    <div class="ligne total"><span>{{ __('voadix.a_payer') }}</span><strong>{{ $m->prix($montants['ttc'], $tarif->devise) }}</strong></div>
    <p class="note">{{ __('voadix.dom_ensuite', ['prix' => $m->prix($tarif->montants('renouvellement')['ttc'], $tarif->devise)]) }}</p>
    @if ($tarif->registraire->estManuel())<p class="note">{{ __('voadix.dom_manuel', ['ext' => $tarif->extension]) }} {{ $type === 'enregistrement' ? __('voadix.dom_manuel_pris') : '' }}</p>@endif
    <label class="accord"><input type="checkbox" name="conditions" value="1" required><span>{{ __('voadix.conditions') }}</span></label>
    @error('conditions')<p class="erreur">{{ $message }}</p>@enderror
    <button class="bouton" @disabled(empty($moyens))>{{ __('voadix.commander') }}</button>
  </aside>
</form></section>
@endsection
