@php
  $m = \App\Support\Marque::courante();
  $familles = config('voadix.familles');
  $lienDe = fn ($service) => $m->lienService($service);
  // La même page dans chaque langue, pour le visiteur et les moteurs de recherche.
  $route = request()->route()?->getName();
  $langues = collect(config('voadix.langues'))->map(function ($nom, $l) use ($route, $m) {
      if (! $route || ! preg_match('/^voadix\.[a-z]{2}\./', $route)) {
          return ['nom' => $nom, 'lien' => route("voadix.{$l}.home")];
      }
      $suffixe = substr($route, 10);
      // Une page de confirmation vit dans la session : on y change de langue sans rien perdre.
      return ['nom' => $nom, 'lien' => route("voadix.{$l}.{$suffixe}", request()->route()->parameters() + request()->query())];
  });
  $indexable = isset($route) && preg_match('/\.(home|service|domaines\.(recherche|transfert))$/', $route) && ! request()->query();
@endphp
<!doctype html>
<html lang="{{ $m->langue }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>@yield('titre')</title>
  <meta name="description" content="@yield('resume', __('voadix.accueil_texte'))">
  @if ($indexable)
    <link rel="canonical" href="{{ $langues[$m->langue]['lien'] }}">
    @foreach ($langues as $l => $x)<link rel="alternate" hreflang="{{ $l }}" href="{{ $x['lien'] }}">@endforeach
    <link rel="alternate" hreflang="x-default" href="{{ $langues['en']['lien'] }}">
  @else
    <meta name="robots" content="noindex">
  @endif
  <meta property="og:site_name" content="VOADIX">
  <meta property="og:title" content="@yield('titre')">
  <meta property="og:description" content="@yield('resume', __('voadix.accueil_texte'))">
  <meta name="theme-color" content="#0b192c">
  <link rel="icon" href="{{ asset('voadix/icone.svg') }}" type="image/svg+xml">
  <link rel="preload" href="{{ asset('voadix/archivo.woff2') }}" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="{{ asset('voadix/voadix.css') }}?v={{ filemtime(public_path('voadix/voadix.css')) }}">
</head>
<body>
<a class="aller" href="#contenu">{{ __('voadix.aller') }}</a>
<header class="tete">
  <div class="large">
    <a class="marque" href="{{ $m->lien('home') }}">VOADIX</a>
    <nav class="nav" aria-label="{{ __('voadix.services') }}">
      @foreach ($familles as $f => $services)
        <details name="nav"><summary>{{ __("voadix.familles.$f") }}</summary><ul>
          @foreach ($services as $a => $s)<li><a href="{{ $lienDe($s) }}">{{ __("voadix.pages.$a.menu") }}</a></li>@endforeach
          @if ($f === 'domains')<li><a href="{{ $m->lien('domaines.transfert') }}">{{ __('voadix.dom_transfert') }}</a></li>@endif
        </ul></details>
      @endforeach
    </nav>
    <details class="mobile" name="nav"><summary class="ouvrir">{{ __('voadix.menu') }}</summary><div>
      @foreach ($familles as $f => $services)
        <section><h3>{{ __("voadix.familles.$f") }}</h3><ul>
          @foreach ($services as $a => $s)<li><a href="{{ $lienDe($s) }}">{{ __("voadix.pages.$a.menu") }}</a></li>@endforeach
          @if ($f === 'domains')<li><a href="{{ $m->lien('domaines.transfert') }}">{{ __('voadix.dom_transfert') }}</a></li>@endif
        </ul></section>
      @endforeach
    </div></details>
    <a class="compte" href="{{ $m->lien('portail.tableau-bord') }}">{{ auth('client')->check() ? __('voadix.compte.mon_compte') : __('voadix.compte.connexion') }}</a>
    <details class="langues" name="nav"><summary aria-label="{{ __('voadix.langue') }}">{{ strtoupper($m->langue) }}</summary><ul>
      @foreach ($langues as $l => $x)
        <li><a href="{{ $x['lien'] }}" hreflang="{{ $l }}" lang="{{ $l }}" @if ($l === $m->langue) aria-current="page" @endif>{{ $x['nom'] }}</a></li>
      @endforeach
    </ul></details>
  </div>
</header>
<main id="contenu">@yield('sous-menu')@yield('contenu')</main>
@includeWhen($indexable, 'voadix._moyens')
<footer class="pied">
  <div class="large">
    <div class="colonnes">
      @foreach ($familles as $f => $services)
        <section><h2>{{ __("voadix.familles.$f") }}</h2><ul>
          @foreach ($services as $a => $s)<li><a href="{{ $lienDe($s) }}">{{ __("voadix.pages.$a.menu") }}</a></li>@endforeach
        </ul></section>
      @endforeach
      <section><h2>{{ __('voadix.contact') }}</h2><ul>
        <li><a href="{{ $m->whatsapp(__('voadix.bonjour')) }}" target="_blank" rel="noopener">WhatsApp</a></li>
        @if (config('voadix.email'))<li><a href="mailto:{{ config('voadix.email') }}">{{ config('voadix.email') }}</a></li>@endif
        <li><a href="{{ $m->lien('portail.tableau-bord') }}">{{ __('voadix.espace_client') }}</a></li>
      </ul></section>
    </div>
    <div class="bas">
      <div><p class="marque">VOADIX</p><p>{{ __('voadix.slogan') }}</p></div>
      <div class="droits"><p>Copyright © {{ config('voadix.depuis') }}-{{ max(2027, now()->year) }} VOADIX {{ __('voadix.pied') }}</p>
        <p>{{ __('voadix.compagnie') }}</p></div>
    </div>
  </div>
</footer>
@if ($indexable)
  {{-- Proposée par le navigateur, jamais imposée : une redirection automatique
       cacherait les autres langues aux moteurs de recherche. --}}
  @foreach ($langues as $l => $x)
    @continue($l === $m->langue)
    @php $mots = __('voadix.proposer', [], $l); @endphp
    <aside class="proposer" data-langue="{{ $l }}" lang="{{ $l }}" aria-label="{{ $mots['question'] }}" data-nosnippet hidden>
      <p>{{ $mots['question'] }}</p>
      <div class="actions"><a class="bouton" href="{{ $x['lien'] }}" hreflang="{{ $l }}">{{ $mots['voir'] }}</a><button class="lien" type="button">{{ $mots['non'] }}</button></div>
    </aside>
  @endforeach
@endif
<script>
(function () {
  var menus = document.querySelectorAll('.tete details');
  function fermer(sauf) { menus.forEach(function (d) { if (d !== sauf) d.open = false; }); }
  menus.forEach(function (d) { d.addEventListener('toggle', function () { if (d.open) fermer(d); }); });
  document.addEventListener('click', function (e) { if (!e.target.closest('.tete details')) fermer(); });
  document.addEventListener('keydown', function (e) {
    var ouvert = document.querySelector('.tete details[open]');
    if (e.key === 'Escape' && ouvert) { fermer(); ouvert.querySelector('summary').focus(); }
  });

  // Une langue choisie ou refusée l'est pour de bon : on ne repose pas la question.
  function retenir() { try { localStorage.setItem('voadix-langue', '1'); } catch (e) {} }
  document.querySelectorAll('.langues a, .proposer a').forEach(function (a) { a.addEventListener('click', retenir); });
  var deja; try { deja = localStorage.getItem('voadix-langue'); } catch (e) { deja = '1'; }
  var connues = @json(array_keys(config('voadix.langues')));
  var voulue = (navigator.languages || [navigator.language || '']).map(function (l) {
    l = l.slice(0, 2).toLowerCase();
    return l === 'ht' ? 'fr' : l; // Le site n'a pas de créole : le français en est le plus proche.
  }).find(function (l) { return connues.indexOf(l) >= 0; });
  var carte = !deja && voulue && document.querySelector('.proposer[data-langue="' + voulue + '"]');
  if (carte) {
    carte.hidden = false;
    carte.querySelector('button').addEventListener('click', function () { retenir(); carte.hidden = true; });
  }
})();
</script>
</body>
</html>
