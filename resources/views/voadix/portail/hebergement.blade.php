@extends('voadix.base')
@php $m = \App\Support\Marque::courante(); @endphp
@section('titre', $m->mot($compte ? 'Accès à votre hébergement' : 'Ce lien n\'est plus valable').' | VOADIX')
@section('contenu')
<section class="bande compte-page"><div class="large fiche">
  @if (! $compte)
    <h1>{{ $m->mot('Ce lien n\'est plus valable') }}</h1>
    <p>{{ $m->mot('Vos accès restent visibles dans votre espace client, sauf le mot de passe. Écrivez-nous pour en recevoir un nouveau.') }}</p>
    <p><a class="bouton" href="{{ $m->lien('portail.services') }}">{{ __('voadix.compte.nav_services') }}</a></p>
  @else
    <h1 style="overflow-wrap:anywhere">{{ $compte->domaine }}</h1>
    @if ($compte->statut === 'suspendu')<div class="alerte" role="alert">{{ $m->mot('Cet hébergement est suspendu.') }} <a href="{{ $m->lien('portail.factures') }}">{{ $m->mot('Voir mes factures') }}</a></div>@endif
    <dl>
      <dt class="note">{{ $m->mot('Identifiant') }}</dt><dd class="code" style="margin:0 0 .6rem">{{ $compte->identifiant }}</dd>
      @if ($compte->mot_de_passe)<dt class="note">{{ $m->mot('Mot de passe') }}</dt><dd class="code" style="margin:0 0 .6rem">{{ $compte->mot_de_passe }}</dd>@endif
      <dt class="note">{{ $m->mot('Serveurs de noms') }}</dt><dd class="code" style="margin:0 0 .6rem">{{ $compte->serveur->ns1 }}<br>{{ $compte->serveur->ns2 }}</dd>
    </dl>
    <p class="note">{{ $m->mot($compte->mot_de_passe ? 'Changez ce mot de passe après votre première connexion.' : 'Le mot de passe n\'est plus affiché ici. Si vous ne l\'avez pas gardé, écrivez-nous pour en recevoir un nouveau.') }}</p>
    <p><a class="bouton" href="{{ $panneau }}" rel="noopener noreferrer">{{ $m->mot('Ouvrir le panneau d\'hébergement') }}</a></p>
  @endif
</div></section>
@endsection
