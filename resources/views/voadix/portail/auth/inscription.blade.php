@extends('voadix.portail.auth.cadre')
@section('page', __('voadix.compte.inscription'))
@section('texte', __('voadix.compte.inscription_texte'))
@section('corps')
@php $m = \App\Support\Marque::courante(); @endphp
<form method="POST" action="{{ $m->lien('portail.inscription.post') }}">@csrf
  <div class="champ"><label for="nom">{{ __('voadix.nom_complet') }}</label><input type="text" id="nom" name="nom" value="{{ old('nom') }}" autocomplete="name" required maxlength="150"></div>
  <div class="champ"><label for="entreprise">{{ __('voadix.organisation') }} <span class="note">({{ __('voadix.facultatif') }})</span></label><input type="text" id="entreprise" name="entreprise" value="{{ old('entreprise') }}" autocomplete="organization" maxlength="200"></div>
  <div class="champ"><label for="email">{{ __('voadix.email') }}</label><input type="email" id="email" name="email" value="{{ old('email') }}" autocomplete="email" required maxlength="190"></div>
  <div class="champ"><label for="telephone">{{ __('voadix.telephone') }} <span class="note">({{ __('voadix.facultatif') }})</span><small>{{ __('voadix.telephone_aide') }}</small></label><input type="tel" id="telephone" name="telephone" value="{{ old('telephone') }}" autocomplete="tel" maxlength="40"></div>
  <div class="champ"><label for="password">{{ __('voadix.compte.mdp') }}<small>{{ __('voadix.compte.mdp_aide') }}</small></label><input type="password" id="password" name="password" autocomplete="new-password" required></div>
  <div class="champ"><label for="password_confirmation">{{ __('voadix.compte.mdp_confirmer') }}</label><input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required></div>
  <button class="bouton">{{ __('voadix.compte.creer') }}</button>
</form>
<p>{{ __('voadix.compte.deja_compte') }} <a href="{{ $m->lien('portail.connexion') }}">{{ __('voadix.compte.connexion') }}</a></p>
@endsection
