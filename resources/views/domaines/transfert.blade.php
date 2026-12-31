@extends('layouts.public')
@section('title', 'Transférer un nom de domaine | GOVIBE Innovation Hub')
@section('description', 'Amenez chez GOVIBE un nom de domaine enregistré ailleurs.')
@section('head') @include('domaines._style') @endsection

@section('content')
@php $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ','); @endphp
<div class="dm">
  <section class="dm-tete">
    <div class="dm-wrap">
      <h1>Transférer un domaine</h1>
      <p>Votre nom est enregistré ailleurs ? Amenez-le chez GOVIBE.</p>
    </div>
  </section>
  <section class="dm-corps">
    <div class="dm-wrap">
      @if ($tarifs->isEmpty())
        <div class="dm-alerte">Le transfert en ligne n'est pas ouvert en ce moment.
          <a href="https://wa.me/{{ $whatsapp }}?text={{ rawurlencode('Bonjour GOVIBE, je veux transférer un nom de domaine.') }}" target="_blank" rel="noopener">Écrivez-nous sur WhatsApp</a>,
          nous le faisons avec vous.</div>
      @else
        @if ($saisie !== '')
          <div class="dm-alerte" role="alert">Ce nom n'est pas valide, ou son extension ne se transfère pas encore en ligne.</div>
        @endif
        <form class="dm-form" method="GET" action="{{ route('domaines.transfert') }}">
          <input type="text" name="nom" value="{{ $saisie }}" maxlength="253" required placeholder="monentreprise.com"
                 aria-label="Nom de domaine à transférer" autocapitalize="none" autocomplete="off" spellcheck="false">
          <button type="submit" class="dm-bouton">Continuer</button>
        </form>
        <div class="dm-exts">
          @foreach ($tarifs as $t)
            <span class="dm-ext"><strong>.{{ $t->extension }}</strong> {{ $f($t->montants('transfert')['ttc']) }} {{ $t->devise }}</span>
          @endforeach
        </div>
        <div class="dm-bloc" style="margin-top:20px">
          <h2>Avant de commencer</h2>
          <ol style="padding-left:20px;line-height:1.8;font-size:14.5px">
            <li>Déverrouillez le domaine chez votre fournisseur actuel.</li>
            <li>Demandez-lui le code de transfert, aussi appelé « code EPP » ou « code d'autorisation ».</li>
            <li>Le domaine doit avoir été enregistré ou transféré depuis plus de 60 jours.</li>
          </ol>
        </div>
      @endif
    </div>
  </section>
</div>
@endsection
