@extends('voadix.portail.auth.cadre')
@section('page', __('voadix.compte.connexion'))
@section('texte', __('voadix.compte.connexion_texte'))
@section('corps')
@php $m = \App\Support\Marque::courante(); @endphp
<form method="POST" action="{{ $m->lien('portail.connexion.post') }}">@csrf
  <div class="champ"><label for="email">{{ __('voadix.email') }}</label><input type="email" id="email" name="email" value="{{ old('email') }}" autocomplete="email" required maxlength="190"></div>
  <div class="champ"><label for="password">{{ __('voadix.compte.mdp') }}</label><input type="password" id="password" name="password" autocomplete="current-password" required></div>
  <label class="accord"><input type="checkbox" name="memoire" value="1"><span>{{ __('voadix.compte.memoire') }}</span></label>
  <button class="bouton">{{ __('voadix.compte.connexion') }}</button>
</form>
<p><a href="{{ $m->lien('portail.oubli') }}">{{ __('voadix.compte.oublie') }}</a></p>
<p>{{ __('voadix.compte.pas_compte') }} <a href="{{ $m->lien('portail.inscription') }}">{{ __('voadix.compte.creer') }}</a></p>
@endsection
