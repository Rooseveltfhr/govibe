@extends('voadix.portail.auth.cadre')
@section('page', __('voadix.compte.nouveau'))
@section('texte', __('voadix.compte.mdp_aide'))
@section('corps')
@php $m = \App\Support\Marque::courante(); @endphp
<form method="POST" action="{{ $m->lien('portail.nouveau.post') }}">@csrf
  <input type="hidden" name="jeton" value="{{ $jeton }}">
  <div class="champ"><label for="email">{{ __('voadix.email') }}</label><input type="email" id="email" name="email" value="{{ old('email', $email) }}" autocomplete="email" required maxlength="190"></div>
  <div class="champ"><label for="password">{{ __('voadix.compte.nouveau') }}</label><input type="password" id="password" name="password" autocomplete="new-password" required></div>
  <div class="champ"><label for="password_confirmation">{{ __('voadix.compte.mdp_confirmer') }}</label><input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required></div>
  <button class="bouton">{{ __('voadix.compte.nouveau_bouton') }}</button>
</form>
<p><a href="{{ $m->lien('portail.connexion') }}">{{ __('voadix.compte.retour_connexion') }}</a></p>
@endsection
