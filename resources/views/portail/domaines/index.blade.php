@extends('portail.layout')
@section('titre', 'Mes domaines')

@section('contenu')
<div class="pf-page">
  @if (session('succes'))<div class="pf-avis pf-avis-ok">{{ session('succes') }}</div>@endif
  @if (session('avertissement'))<div class="pf-avis pf-avis-erreur">{{ session('avertissement') }}</div>@endif

  <h1 class="pf-titre">Mes domaines</h1>
  <p class="pf-sous">Vos noms de domaine, leur échéance et leurs réglages.</p>

  @if ($commandes->isNotEmpty())
    <div class="pf-carte">
      <div class="pf-carte-tete"><h2>En cours</h2></div>
      @foreach ($commandes as $c)
        <div class="pf-ligne">
          <span class="ico"><i class="fas fa-hourglass-half"></i></span>
          <span class="txt"><strong>{{ $c->nom }}</strong>
            <small>{{ $c->type_libelle }} &middot; {{ $c->montant_affiche }} &middot; {{ $c->reference }}</small></span>
          <span class="pf-etat e-en_cours">{{ $c->statut_client }}</span>
        </div>
      @endforeach
    </div>
  @endif

  <div class="pf-carte">
    <div class="pf-carte-tete"><h2>Domaines</h2>
      <a href="{{ route('domaines.recherche') }}" style="font-size:.83rem">Ajouter un domaine</a></div>
    @forelse ($domaines as $d)
      <a class="pf-ligne" href="{{ route('portail.domaines.show', $d) }}" style="text-decoration:none;color:inherit">
        <span class="ico"><i class="fas fa-globe"></i></span>
        <span class="txt"><strong>{{ $d->nom }}</strong>
          <small>{{ $d->expire_le ? 'Échéance le '.$d->expire_le->format('d/m/Y') : 'Échéance inconnue' }}</small></span>
        <span class="pf-etat e-{{ $d->statut === 'sorti' || $d->estExpire() ? 'termine' : ($d->joursRestants() !== null && $d->joursRestants() <= 30 ? 'en_cours' : 'actif') }}">{{ $d->statut_libelle }}</span>
      </a>
    @empty
      <div class="pf-vide"><i class="fas fa-globe"></i> Aucun domaine pour le moment.</div>
    @endforelse
  </div>
  @if ($domaines->hasPages())<div style="margin-top:1rem">{{ $domaines->links() }}</div>@endif
</div>
@endsection
