@extends('layouts.public')
@section('title', 'Commande '.$commande->reference.' | GOVIBE Innovation Hub')
@section('head') @include('domaines._style') @endsection

@section('content')
<div class="dm">
  <section class="dm-corps" style="padding-top:44px">
    <div class="dm-wrap" style="max-width:640px">
      <div class="dm-bloc">
        <h1 style="font-family:'Anton',sans-serif;font-weight:400;font-size:28px;margin:0 0 10px;overflow-wrap:anywhere">
          {{ $avertissement ? 'Paiement à terminer' : 'Commande enregistrée' }}
        </h1>
        @if ($avertissement)
          <div class="dm-alerte" role="alert">{{ $avertissement }}</div>
          <p>Aucun domaine n'est réservé tant que le paiement n'est pas fait.
            <a href="{{ route('domaines.commande', ['nom' => $commande->nom, 'type' => $commande->type]) }}">Recommencer</a></p>
        @else
          <p style="line-height:1.7">Notre équipe vérifie votre paiement. Dès qu'il est confirmé,
            {{ $commande->type === 'transfert' ? 'le transfert de' : 'l\'enregistrement de' }}
            <strong>{{ $commande->nom }}</strong> démarre et vous recevez un e-mail à {{ $commande->email }}.</p>
        @endif
        <div class="dm-ligne"><span>Référence</span><strong>{{ $commande->reference }}</strong></div>
        <div class="dm-ligne"><span>Domaine</span><strong>{{ $commande->nom }}</strong></div>
        <div class="dm-ligne"><span>Montant</span><strong>{{ $commande->montant_affiche }}</strong></div>
        <p class="dm-aide" style="margin-top:14px;line-height:1.6">Pour gérer votre domaine, ouvrez votre
          <a href="{{ route('portail.inscription') }}">espace client</a> avec la même adresse e-mail.
          Une question ? <a href="https://wa.me/{{ $whatsapp }}?text={{ rawurlencode('Commande '.$commande->reference) }}" target="_blank" rel="noopener">WhatsApp</a></p>
      </div>
    </div>
  </section>
</div>
@endsection
