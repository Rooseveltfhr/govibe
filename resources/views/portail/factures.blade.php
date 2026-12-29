@extends('portail.layout')
@section('titre', 'Factures')

@section('contenu')
{{-- Au téléphone, l'état et le montant comptent plus que la date d'émission. --}}
<style>@media (max-width:640px){.pf-factures :is(th,td):nth-child(2),.pf-factures :is(th,td):nth-child(3){display:none}}</style>
<div class="pf-page">
  <h1 class="pf-titre">Factures</h1>
  <p class="pf-sous">Vos factures GOVIBE, toutes activités confondues.</p>

  <div class="pf-carte">
    @if ($factures->isEmpty())
      <div class="pf-vide">
        <i class="fas fa-file-invoice"></i>
        Aucune facture pour le moment.
      </div>
    @else
      <table class="pf-factures">
        <thead>
          <tr><th>Référence</th><th>Émise le</th><th>Échéance</th><th>Statut</th><th class="num">Total</th></tr>
        </thead>
        <tbody>
          @foreach ($factures as $f)
            <tr>
              <td><a href="{{ route('portail.factures.show', $f->reference) }}"><strong>{{ $f->reference }}</strong></a></td>
              <td>{{ $f->issued_date?->format('d/m/Y') ?? '—' }}</td>
              <td>{{ $f->due_date?->format('d/m/Y') ?? '—' }}</td>
              <td>{{ \App\Models\Invoice::statutsClient()[$f->status] ?? $f->status }}</td>
              <td class="num">{{ number_format((float) $f->total, 2, ',', ' ') }} {{ $f->devise }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    @endif
  </div>

  @if ($factures->hasPages())
    <div style="margin-top:1rem">{{ $factures->links() }}</div>
  @endif
</div>
@endsection
