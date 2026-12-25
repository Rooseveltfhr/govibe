@extends('voadix.portail.auth.cadre')
@section('page', __('voadix.compte.verif'))
@section('texte', __('voadix.compte.verif_texte', ['email' => $compte->email]))
@section('corps')
@php $m = \App\Support\Marque::courante(); @endphp
<p>{{ __('voadix.compte.verif_raison') }}</p>
<form method="POST" action="{{ $m->lien('portail.verification.renvoyer') }}">@csrf
  <button class="bouton">{{ __('voadix.compte.verif_renvoyer') }}</button>
</form>
<p><a href="{{ $m->whatsapp(__('voadix.compte.verif_aide')) }}" target="_blank" rel="noopener">{{ __('voadix.ecrire') }}</a></p>
<form method="POST" action="{{ $m->lien('portail.deconnexion') }}">@csrf<button class="lien">{{ __('voadix.compte.sortir') }}</button></form>
@endsection
