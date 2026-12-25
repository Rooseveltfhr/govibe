@extends('portail.layout')
@section('titre', $domaine->nom)

@section('contenu')
@include('domaines._style')
<div class="pf-page dm">
  @if (session('succes'))<div class="pf-avis pf-avis-ok">{{ session('succes') }}</div>@endif
  @if ($errors->any())<div class="pf-avis pf-avis-erreur" role="alert">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

  <a href="{{ route('portail.domaines.index') }}" style="font-size:.85rem">Tous mes domaines</a>
  <h1 class="pf-titre" style="margin-top:.6rem;overflow-wrap:anywhere">{{ $domaine->nom }}</h1>
  <p class="pf-sous">{{ $domaine->statut_libelle }}@if ($domaine->expire_le) &middot; échéance le {{ $domaine->expire_le->format('d/m/Y') }}@endif</p>

  @if (session('code_depart'))
    <div class="pf-avis pf-avis-attente">Code de transfert, affiché une seule fois :
      <strong style="font-size:1.1rem;overflow-wrap:anywhere">{{ session('code_depart') }}</strong></div>
  @endif

  @if ($domaine->renouvelable() && $tarif && ! $domaine->estExpire())
    <div class="pf-carte"><div class="pf-carte-corps" style="display:flex;gap:1rem;align-items:center;justify-content:space-between;flex-wrap:wrap">
      <span>Renouveler pour 12 mois : <strong>{{ number_format($tarif->montants('renouvellement')['ttc'], 2, ',', ' ') }} {{ $tarif->devise }}</strong></span>
      <a class="dm-bouton" href="{{ route('portail.domaines.renouveler', $domaine) }}">Renouveler</a>
    </div></div>
  @endif

  @if (! $domaine->pilotable())
    <div class="pf-avis pf-avis-attente">{{ $domaine->registraire->estManuel() ? 'Pour changer les réglages DNS de ce domaine, contactez l\'équipe GOVIBE.' : 'Ce domaine ne se gère pas en ligne. Contactez l\'équipe GOVIBE.' }}</div>
  @else
    <div class="pf-carte">
      <div class="pf-carte-tete"><h2>Réglages DNS</h2></div>
      <div class="pf-carte-corps">
        @if ($panne)
          <div class="pf-avis pf-avis-attente">{{ $panne }}</div>
        @else
          <div style="overflow-x:auto">
          <table style="min-width:520px">
            <thead><tr><th>Type</th><th>Nom</th><th>Valeur</th><th></th></tr></thead>
            <tbody>
              @forelse ($dns as $r)
                <tr>
                  <td><strong>{{ $r['type'] }}</strong></td><td>{{ $r['hote'] }}</td>
                  <td style="overflow-wrap:anywhere">{{ $r['priorite'] !== null ? $r['priorite'].' ' : '' }}{{ $r['valeur'] }}</td>
                  <td><form method="POST" action="{{ route('portail.domaines.dns.supprimer', [$domaine, $r['id']]) }}"
                        onsubmit="return confirm('Supprimer cet enregistrement ? Le site ou les e-mails qui en dépendent cesseront de fonctionner.')">
                    @csrf @method('DELETE')
                    <button style="background:none;border:0;color:#DC2626;cursor:pointer;font:inherit">Supprimer</button></form></td>
                </tr>
              @empty
                <tr><td colspan="4">Aucun enregistrement.</td></tr>
              @endforelse
            </tbody>
          </table>
          </div>
          <form method="POST" action="{{ route('portail.domaines.dns.ajouter', $domaine) }}" class="dm-grille" style="margin-top:1.2rem">
            @csrf
            <div class="dm-champ"><label for="type">Type</label>
              <select id="type" name="type">@foreach ($types as $t)<option @selected(old('type') === $t)>{{ $t }}</option>@endforeach</select></div>
            <div class="dm-champ"><label for="hote">Nom <span class="dm-aide">@ pour le domaine lui-même</span></label>
              <input id="hote" name="hote" value="{{ old('hote', '@') }}" required></div>
            <div class="dm-champ dm-large"><label for="valeur">Valeur</label><input id="valeur" name="valeur" value="{{ old('valeur') }}" required></div>
            <div class="dm-champ" id="champPriorite"><label for="priorite">Priorité (MX)</label><input id="priorite" name="priorite" type="number" min="0" max="65535" value="{{ old('priorite', 10) }}"></div>
            <input type="hidden" name="ttl" value="300">
            <div class="dm-large"><button class="dm-bouton">Ajouter</button></div>
          </form>
          <script>
            (function () { var t = document.getElementById('type'), p = document.getElementById('champPriorite');
              function m() { p.hidden = t.value !== 'MX'; } t.addEventListener('change', m); m(); })();
          </script>
        @endif
      </div>
    </div>

    <div class="pf-carte">
      <div class="pf-carte-tete"><h2>Serveurs de noms</h2></div>
      <form method="POST" action="{{ route('portail.domaines.serveurs', $domaine) }}" class="pf-carte-corps"
            onsubmit="return confirm('Changer les serveurs de noms ? Les réglages DNS ci-dessus ne seront plus utilisés.')">
        @csrf
        <div class="dm-champ"><label for="serveurs">Un par ligne <span class="dm-aide">À changer seulement si votre hébergeur vous le demande.</span></label>
          <textarea id="serveurs" name="serveurs" rows="4" style="width:100%;box-sizing:border-box;font:inherit;font-size:16px;padding:11px;border:1px solid var(--t);border-radius:10px">{{ old('serveurs', implode("\n", $domaine->serveurs ?? [])) }}</textarea></div>
        <button class="dm-bouton" style="margin-top:.8rem">Enregistrer</button>
      </form>
    </div>

    <div class="pf-carte">
      <div class="pf-carte-tete"><h2>Verrou et départ</h2></div>
      <div class="pf-carte-corps">
        <p style="margin-top:0">{{ $domaine->verrouille ? 'Le domaine est verrouillé : personne ne peut le transférer ailleurs.' : 'Le domaine est déverrouillé : il peut être transféré avec son code.' }}</p>
        @unless ($domaine->verrouille)
          <form method="POST" action="{{ route('portail.domaines.verrouiller', $domaine) }}" style="margin-bottom:1rem">@csrf<button class="dm-bouton">Verrouiller</button></form>
        @endunless
        <form method="POST" action="{{ route('portail.domaines.partir', $domaine) }}">
          @csrf
          <div class="dm-champ"><label for="mot_de_passe">Quitter GOVIBE avec ce domaine <span class="dm-aide">Votre mot de passe déverrouille le domaine et affiche son code de transfert.</span></label>
            <input type="password" id="mot_de_passe" name="mot_de_passe" autocomplete="current-password" required></div>
          <button class="dm-bouton" style="margin-top:.8rem">Obtenir le code</button>
        </form>
      </div>
    </div>
  @endif
</div>
@endsection
