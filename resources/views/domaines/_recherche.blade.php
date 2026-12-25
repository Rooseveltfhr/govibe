{{-- Le champ de recherche et les prix affichés sous lui. --}}
@php $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ','); @endphp
<div class="dm">
  <form class="dm-form" method="GET" action="{{ route('domaines.recherche') }}" role="search">
    <input type="text" name="q" value="{{ $q }}" maxlength="100" required placeholder="Le nom que vous voulez"
           aria-label="Nom de domaine à rechercher" autocapitalize="none" autocomplete="off" spellcheck="false">
    <button type="submit" class="dm-bouton">Rechercher</button>
  </form>
  <div class="dm-exts">
    @foreach ($tarifs->take(8) as $t)
      <span class="dm-ext"><strong>.{{ $t->extension }}</strong>
        {{ $f($t->montants('enregistrement')['ttc'] / 12) }} {{ $t->devise }}/mois, soit {{ $f($t->montants('enregistrement')['ttc']) }} {{ $t->devise }} payés pour 12 mois</span>
    @endforeach
  </div>
</div>
