@extends('voadix.portail.auth.cadre')
@section('page', __('voadix.compte.oubli'))
@section('texte', __('voadix.compte.oubli_texte'))
@section('corps')
@php $m = \App\Support\Marque::courante(); @endphp
<form method="POST" action="{{ $m->lien('portail.oubli.post') }}">@csrf
  <div class="champ"><label for="email">{{ __('voadix.email') }}</label><input type="email" id="email" name="email" value="{{ old('email') }}" autocomplete="email" required maxlength="190"></div>
  <button class="bouton">{{ __('voadix.compte.oubli_bouton') }}</button>
</form>
<p><a href="{{ $m->lien('portail.connexion') }}">{{ __('voadix.compte.retour_connexion') }}</a></p>
@endsection
