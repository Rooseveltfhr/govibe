@php $m = \App\Support\Marque::courante(); @endphp
<ul class="rangees">
  @forelse ($factures as $f)
    <li><div><strong>{{ $objets[$f->id] ?? $f->reference }}</strong>
        <span class="note">{{ $f->reference }} · {{ __('voadix.compte.emise') }} {{ $m->date($f->issued_date) }}@if ($f->due_date && in_array($f->status, ['sent', 'overdue'])) · {{ __('voadix.compte.echeance') }} {{ $m->date($f->due_date) }}@endif</span></div>
      <span class="montant">{{ $m->prix($f->total, $f->devise) }}</span>
      <span class="etat {{ ['paid' => 'actif', 'cancelled' => 'termine', 'overdue' => 'retard'][$f->status] ?? 'en_cours' }}">{{ __("voadix.compte.facture_{$f->status}") }}</span>
      @if (in_array($f->status, ['sent', 'overdue']))<a href="{{ $m->whatsapp(__('voadix.compte.facture_message', ['reference' => $f->reference])) }}" target="_blank" rel="noopener">{{ __('voadix.compte.facture_payer') }}</a>@endif</li>
  @empty
    <li class="vide">{{ __('voadix.compte.factures_vide') }}</li>
  @endforelse
</ul>
