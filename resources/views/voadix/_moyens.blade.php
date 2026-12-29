@php $moyens = \App\Support\LogosPaiement::annonces(); @endphp
@if ($moyens)
<section class="paiements"><div class="large">
  <h2>{{ __('voadix.moyens_titre') }}</h2>
  <ul>
    @foreach ($moyens as $moyen)
      <li @class(['plein' => in_array($moyen['logo'], ['moncash', 'natcash'], true)])>
        @if ($moyen['logo'])<img src="{{ asset("voadix/paiement/{$moyen['logo']}.webp") }}" alt="{{ $moyen['logo'] === 'virement' ? '' : $moyen['nom'] }}" loading="lazy">@endif
        @if (in_array($moyen['logo'], [null, 'virement'], true))<span>{{ $moyen['nom'] }}</span>@endif
      </li>
    @endforeach
  </ul>
</div></section>
@endif
