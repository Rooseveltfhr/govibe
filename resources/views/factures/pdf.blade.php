@php
  // dompdf ne connaît ni flex ni grid : la mise en page tient en tableaux.
  $v = $m->estVoadix();
  $encre = $v ? '#07262B' : '#111827'; $accent = $v ? '#0B6B70' : '#DC2626';
  $p = fn ($x) => $m->prix($x, $f->devise);
  $etat = $m->mot(\App\Models\Invoice::statutsClient()[$f->status] ?? 'Brouillon');
  $qte = fn ($q) => rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.');
@endphp
<!DOCTYPE html>
<html lang="{{ $m->langue }}">
<head>
<meta charset="UTF-8">
<title>{{ $m->mot('Facture') }} {{ $f->reference }}</title>
<style>
@page { margin: 42px 46px 70px; }
body { font-family: DejaVu Sans, sans-serif; font-size: 9.5pt; color: {{ $encre }}; line-height: 1.45; }
table { width: 100%; border-collapse: collapse; }
td, th { vertical-align: top; text-align: left; padding: 0; }
.d { text-align: right; } .gris { color: #5b6b70; }
.nom { font-size: 17pt; font-weight: bold; color: {{ $accent }}; }
h1 { font-size: 17pt; margin: 0; }
.bloc { margin-top: 30px; }
.lignes th { font-size: 8.5pt; color: #5b6b70; font-weight: normal; border-bottom: 1.5px solid {{ $encre }}; padding: 0 8px 6px 0; }
.lignes td { border-bottom: 1px solid #dde4e5; padding: 9px 8px 9px 0; }
.lignes .d { padding-right: 0; padding-left: 8px; white-space: nowrap; }
.totaux { width: 55%; margin-left: 45%; margin-top: 12px; } .totaux td { padding: 4px 0; }
.totaux .fin td { font-size: 13pt; font-weight: bold; border-top: 1.5px solid {{ $encre }}; padding-top: 8px; }
.note { margin-top: 26px; padding: 11px 14px; background: #f1f5f5; }
.pied { position: fixed; bottom: -42px; left: 0; right: 0; font-size: 8pt; color: #5b6b70; border-top: 1px solid #dde4e5; padding-top: 8px; }
</style>
</head>
<body>
<div class="pied">{{ $v ? 'VOADIX by GOVIBE · '.config('voadix.domaine') : 'GOVIBE Innovation Hub · Port-au-Prince, Haïti · '.config('govibe.domaine_vitrine') }}</div>

<table><tr>
  <td><span class="nom">{{ $v ? 'VOADIX' : 'GOVIBE Innovation Hub' }}</span></td>
  <td class="d"><h1>{{ $m->mot('Facture') }}</h1><b>{{ $f->reference }}</b></td>
</tr></table>

<table class="bloc"><tr>
  <td style="width:55%"><span class="gris">{{ $m->mot('Facturé à') }}</span><br><b>{{ $f->client?->name }}</b>
    @foreach (array_filter([$f->client?->address, $f->client?->city, $f->client?->email, $f->client?->phone]) as $x)<br>{{ $x }}@endforeach</td>
  <td class="d"><span class="gris">{{ $m->mot('Date') }}</span> {{ $m->date($f->issued_date) }}<br>
    <span class="gris">{{ $m->mot('Échéance') }}</span> {{ $m->date($f->due_date) }}<br><b>{{ $etat }}</b></td>
</tr></table>

<table class="lignes bloc">
  <tr><th>{{ $m->mot('Description') }}</th><th class="d">{{ $m->mot('Quantité') }}</th><th class="d">{{ $m->mot('Prix') }}</th><th class="d">{{ $m->mot('Total') }}</th></tr>
  @foreach ($lignes as $l)
    <tr><td>{{ $l['texte'] }}</td><td class="d">{{ $qte($l['quantite']) }}</td><td class="d">{{ $p($l['prix']) }}</td><td class="d">{{ $p($l['total']) }}</td></tr>
  @endforeach
</table>

<table class="totaux">
  <tr><td class="gris">{{ $m->mot('Sous-total') }}</td><td class="d">{{ $p($f->subtotal) }}</td></tr>
  @if ((float) $f->tax_amount > 0)<tr><td class="gris">{{ $m->mot('Taxe (:taux %)', ['taux' => $qte((float) $f->tax_rate)]) }}</td><td class="d">{{ $p($f->tax_amount) }}</td></tr>@endif
  @if ((float) $f->discount > 0)<tr><td class="gris">{{ $m->mot('Remise') }}</td><td class="d">- {{ $p($f->discount) }}</td></tr>@endif
  <tr class="fin"><td>{{ $m->mot('Total') }}</td><td class="d">{{ $p($f->total) }}</td></tr>
  @if ($f->conversion_gelee && $f->estAPayer())
    <tr><td class="gris">{{ $m->mot('Ou, en gourdes') }}</td><td class="d">{{ $m->prix($f->montant_converti, $f->devise_convertie) }}</td></tr>
  @endif
</table>

@if ($f->status === 'paid' && ($f->paid_at || $f->payment_method))
  <div class="note">{{ $f->paid_at ? $m->mot('Payée le :date', ['date' => (string) $m->date($f->paid_at)]) : $etat }}@if ($f->payment_method) · {{ $f->payment_method }}@endif
    @if ($f->paiement) · {{ $m->prix($f->paiement->montant, $f->paiement->devise) }} · {{ $f->paiement->reference }}@endif</div>
@elseif ($f->estAPayer())
  <div class="note">{{ $m->mot('Payer en ligne : :lien', ['lien' => $m->lien('portail.factures.show', $f->reference)]) }}</div>
@endif
@if ($f->notes)<div class="note">{!! nl2br(e($f->notes)) !!}</div>@endif
</body>
</html>
