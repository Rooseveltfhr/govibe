<ul class="rangees">
  @forelse ($services as $s)
    <li><div><strong>{{ $s['titre'] }}</strong><span class="note">{{ implode(' · ', array_filter([$s['unite'], $s['detail'], $s['reference'] ?? null])) }}</span>
      @if ($h = $s['hebergement'] ?? null)<a href="{{ \App\Support\Marque::courante()->lien('portail.services.hebergement', $h) }}">{{ \App\Support\Marque::courante()->mot('Gérer l\'hébergement de :domaine', ['domaine' => $h->domaine]) }}</a>@endif</div>
      <span class="etat {{ $s['etat'] }}">{{ $s['statut'] }}</span></li>
  @empty
    <li class="vide"><div><strong>{{ __('voadix.compte.services_vide') }}</strong><span class="note">{{ __('voadix.compte.services_vide_aide') }}</span></div>
      <a class="bouton second" href="{{ \App\Support\Marque::courante()->lien('home') }}#services">{{ __('voadix.choisir') }}</a></li>
  @endforelse
</ul>
