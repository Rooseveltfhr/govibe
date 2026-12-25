@extends('voadix.base')
@php
  $m = \App\Support\Marque::courante();
  $menu = __('voadix.pages.'.\App\Support\Marque::adresse($plan->service).'.menu');
  $nom = $plan->traduit('nom', $m->langue);
@endphp
@section('titre', $nom.' | VOADIX')
@section('contenu')
<section class="intro" style="padding-block:2rem"><div class="large"><a href="{{ $m->lienService($plan->service) }}">{{ $menu }}</a><h1 style="max-width:none;margin-top:.6rem">{{ $nom }}</h1></div></section>
<section class="bande" style="padding-top:2rem"><form class="large commande" method="POST" action="{{ $m->lien('abonnements.store', $plan) }}" enctype="multipart/form-data">
  @csrf <input type="hidden" name="cycle" value="{{ $cycle }}">
  <div>
    @if ($errors->any())<div class="alerte" role="alert">{{ __('voadix.erreur_form') }}</div>@endif
    <div class="bloc"><h2>{{ __('voadix.vos_infos') }}</h2><div class="grille">
      @foreach ([
          ['nom_complet', __('voadix.nom_complet'), 'name', true, null],
          ['entreprise', __('voadix.organisation'), 'organization', false, null],
          ['email', __('voadix.email'), 'email', true, __('voadix.email_aide')],
          ['whatsapp', __('voadix.telephone'), 'tel', true, __('voadix.telephone_aide')],
      ] as $c)@include('voadix._champ', ['champ' => $c])@endforeach
      @if (\App\Models\Plan::catalogue()[$plan->service]['domaine_requis'] ?? true)
        @include('voadix._champ', ['champ' => ['domaine', __('voadix.domaine_concerne'), 'off', true, null], 'toute' => true])
      @endif
      <div class="champ toute"><label for="besoins">{{ __('voadix.besoins') }} <span class="note" style="font-weight:400">({{ __('voadix.facultatif') }})</span></label>
        <textarea id="besoins" name="besoins" rows="3" maxlength="2000">{{ old('besoins') }}</textarea>@error('besoins')<p class="erreur">{{ $message }}</p>@enderror</div>
    </div></div>
    @include('voadix._paiement')
  </div>
  <aside class="recap">
    <h2>{{ __('voadix.votre_commande') }}</h2>
    <div class="ligne"><span>{{ __('voadix.service') }}</span><strong>{{ $menu }}</strong></div>
    <div class="ligne"><span>{{ __('voadix.offre') }}</span><strong>{{ $nom }}</strong></div>
    <div class="ligne"><span>{{ __('voadix.facturation') }}</span><strong>{{ __("voadix.$cycle") }}</strong></div>
    @if ($plan->essai_jours > 0)<p class="note">{{ trans_choice('voadix.essai', $plan->essai_jours) }}</p>@endif
    @if ($montants['taxe'] > 0)
      <div class="ligne"><span>{{ __('voadix.prix') }}</span><strong>{{ $m->prix($montants['ht'], $plan->devise) }}</strong></div>
      <div class="ligne"><span>{{ __('voadix.taxe', ['taux' => (float) $plan->tca_taux]) }}</span><strong>{{ $m->prix($montants['taxe'], $plan->devise) }}</strong></div>
    @endif
    <div class="ligne total"><span>{{ __('voadix.a_payer') }}</span><strong>{{ $m->prix($montants['ttc'], $plan->devise) }}</strong></div>
    <p class="note">{{ __('voadix.pas_auto') }}</p>
    <button class="bouton" @disabled(empty($moyens))>{{ __('voadix.commander') }}</button>
  </aside>
</form></section>
@endsection
