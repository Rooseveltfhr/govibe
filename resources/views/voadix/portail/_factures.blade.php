@php $m = \App\Support\Marque::courante(); @endphp
<ul class="rangees">
  @forelse ($factures as $f)
    <li><div><a href="{{ $m->lien('portail.factures.show', $f->reference) }}"><strong>{{ $objets[$f->id] ?? $f->reference }}</strong></a>
        <span class="note">{{ $f->reference }} · {{ __('voadix.compte.emise') }} {{ $m->date($f->issued_date) }}@if ($f->due_date && in_array($f->status, ['sent', 'overdue'])) · {{ __('voadix.compte.echeance') }} {{ $m->date($f->due_date) }}@endif</span></div>
      <span class="montant">{{ $m->prix($f->total, $f->devise) }}</span>
      <span class="etat {{ ['paid' => 'actif', 'cancelled' => 'termine', 'overdue' => 'retard'][$f->status] ?? 'en_cours' }}">{{ __("voadix.compte.facture_{$f->status}") }}</span>
      @if (in_array($f->status, ['sent', 'overdue']))<a class="bouton" href="{{ $m->lien('portail.factures.show', $f->reference) }}" aria-label="{{ __('voadix.compte.facture_regler') }} {{ $f->reference }}">{{ __('voadix.compte.facture_payer') }}</a>@endif</li>
  @empty
    <li class="vide">{{ __('voadix.compte.factures_vide') }}</li>
  @endforelse
</ul>
