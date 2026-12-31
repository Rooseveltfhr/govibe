@extends('portail.layout')
@section('titre', $compte ? 'Accès à votre hébergement' : 'Ce lien n\'est plus valable')

@section('contenu')
<div class="pf-page">
  @if (! $compte)
    <h1 class="pf-titre">Ce lien n'est plus valable</h1>
    <p class="pf-sous">Vos accès restent visibles dans votre espace client, sauf le mot de passe. Écrivez-nous pour en recevoir un nouveau.</p>
    <a href="{{ route('portail.services') }}">Mes services</a>
  @else
    <h1 class="pf-titre" style="overflow-wrap:anywhere">{{ $compte->domaine }}</h1>
    <p class="pf-sous">{{ $compte->mot_de_passe ? 'Changez ce mot de passe après votre première connexion.' : 'Le mot de passe n\'est plus affiché ici. Si vous ne l\'avez pas gardé, écrivez-nous pour en recevoir un nouveau.' }}</p>
    @if ($compte->statut === 'suspendu')<div class="pf-avis pf-avis-attente">Cet hébergement est suspendu. <a href="{{ route('portail.factures') }}">Voir mes factures</a></div>@endif
    <div class="pf-carte">
      @foreach (array_filter(['Identifiant' => $compte->identifiant, 'Mot de passe' => $compte->mot_de_passe, 'Serveurs de noms' => $compte->serveur->ns1.', '.$compte->serveur->ns2]) as $l => $v)
        <div class="pf-ligne"><span class="txt"><small>{{ $l }}</small><strong style="user-select:all;overflow-wrap:anywhere">{{ $v }}</strong></span></div>
      @endforeach
    </div>
    <p style="margin-top:1.2rem"><a class="pf-bouton" style="display:inline-block;width:auto;text-decoration:none" href="{{ $panneau }}" rel="noopener noreferrer">Ouvrir le panneau d'hébergement</a></p>
  @endif
</div>
@endsection
