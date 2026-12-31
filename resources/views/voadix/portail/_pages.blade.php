@if ($liste->hasPages())
  <nav class="actions" style="margin-top:1.5rem">
    @if ($liste->previousPageUrl())<a class="bouton second" rel="prev" href="{{ $liste->previousPageUrl() }}">{{ __('voadix.compte.precedent') }}</a>@endif
    @if ($liste->nextPageUrl())<a class="bouton second" rel="next" href="{{ $liste->nextPageUrl() }}">{{ __('voadix.compte.suivant') }}</a>@endif
  </nav>
@endif
