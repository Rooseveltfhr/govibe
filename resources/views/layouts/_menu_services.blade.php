{{-- Le visiteur choisit d'abord ce qu'il veut : site, hébergement, domaine ou e-mail. --}}
@php
  $familles = config('services_web.familles');
  // Une première offre publiée dans l'ERP retire la mention « Bientôt ».
  // Le menu est sur toutes les pages : une base indisponible ne doit pas les éteindre.
  $ouverts = rescue(fn () => \App\Models\Plan::where('actif', true)->distinct()->pluck('service')->all(), [], false);
@endphp
<nav class="sv" aria-label="Services">
  <ul class="sv-liste">
    @foreach ($familles as $cle => $famille)
      <li class="sv-famille">
        <button type="button" class="sv-bouton" aria-expanded="false" aria-controls="sv-{{ $cle }}">
          <i class="fas {{ $famille['icone'] }}" aria-hidden="true"></i>
          <span data-i18n="sv_{{ $cle }}">{{ $famille['nom']['fr'] }}</span>
          <i class="fas fa-chevron-down sv-fleche" aria-hidden="true"></i>
        </button>
        <ul class="sv-menu" id="sv-{{ $cle }}">
          @foreach ($famille['liens'] as $i => $lien)
            @continue($lien['hors_menu'] ?? false)
            <li><a href="{{ isset($lien['route']) ? route($lien['route']) : route('abonnements.service', $lien['segment']) }}">
              <i class="fas {{ $lien['icone'] }}" aria-hidden="true"></i>
              <span data-i18n="sv_{{ $cle }}_{{ $i }}">{{ $lien['nom']['fr'] }}</span>
              @if (($lien['bientot'] ?? false) && ! in_array($lien['service'], $ouverts, true))
                <em data-i18n="sv_bientot">Bientôt</em>
              @endif
            </a></li>
          @endforeach
        </ul>
      </li>
    @endforeach
  </ul>
</nav>
