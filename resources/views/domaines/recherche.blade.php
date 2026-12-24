@extends('layouts.public')
@section('title', 'Rechercher un nom de domaine | GOVIBE Innovation Hub')
@section('description', 'Vérifiez la disponibilité d\'un nom de domaine et enregistrez-le à votre nom.')
@section('head') @include('domaines._style') @endsection

@section('content')
@php $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ','); @endphp
<div class="dm">
  <section class="dm-tete">
    <div class="dm-wrap">
      <h1>Votre nom de domaine</h1>
      <p>Enregistré à votre nom, payé pour 12 mois.</p>
    </div>
  </section>

  <section class="dm-corps">
    <div class="dm-wrap">
      @if ($errors->any())
        <div class="dm-alerte" role="alert">{{ $errors->first() }}</div>
      @endif

      @if ($tarifs->isEmpty())
        <div class="dm-alerte">
          La vente en ligne de domaines n'est pas ouverte en ce moment.
          <a href="https://wa.me/{{ $whatsapp }}" target="_blank" rel="noopener">Écrivez-nous sur WhatsApp</a>,
          nous enregistrons votre nom avec vous.
        </div>
      @else
        <div style="margin-bottom:20px">@include('domaines._recherche')</div>
      @endif

      @if ($recherche && $tarifs->isNotEmpty())
        @if ($recherche['erreur'])
          <div class="dm-alerte" role="alert">{{ $recherche['erreur'] }}</div>
        @endif

        @foreach ($recherche['resultats'] as $r)
          @php $t = $r['tarif']; @endphp
          <div class="dm-res {{ $r['disponible'] ? '' : 'pris' }}">
            <div>
              <strong>{{ $r['nom'] }}</strong>
              <small>{{ ! $r['disponible'] ? 'Non disponible' : ($t->registraire->estManuel() ? 'À confirmer par le registre' : 'Disponible') }}</small>
            </div>
            @if ($r['disponible'])
              <div class="dm-prix">
                <b>{{ $f($t->montants('enregistrement')['ttc']) }} {{ $t->devise }} pour 12 mois</b>
                {{ $f($t->montants('enregistrement')['ttc'] / 12) }} {{ $t->devise }}/mois · renouvellement {{ $f($t->montants('renouvellement')['ttc']) }} {{ $t->devise }}/an
              </div>
              <a class="dm-bouton" href="{{ route('domaines.commande', ['nom' => $r['nom']]) }}">Commander</a>
            @elseif ($t->transfertPossible())
              <a href="{{ route('domaines.commande', ['nom' => $r['nom'], 'type' => 'transfert']) }}" style="font-size:13.5px;color:var(--r)">C'est le mien : le transférer</a>
            @endif
          </div>
        @endforeach
      @endif
    </div>
  </section>
</div>
@endsection
