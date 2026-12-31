@extends('voadix.base')
@section('titre', __('voadix.paiement').' | VOADIX')
@section('contenu')
@php
  $m = \App\Support\Marque::courante();
  $etat = $paiement->estReussi() ? 'pay_ok' : (in_array($paiement->statut, ['echoue', 'expire', 'annule']) ? 'pay_ko' : 'pay_attente');
@endphp
<section class="bande"><div class="large fiche">
  <h1 style="font-size:2.2rem">{{ __("voadix.$etat") }}</h1><p>{{ $facture && $etat === 'pay_ok' ? __('voadix.compte.facture_merci') : __("voadix.{$etat}_texte") }}</p>
  <div class="lignes">
    <div class="ligne"><span>{{ __('voadix.reference') }}</span><strong>{{ $paiement->reference }}</strong></div>
    <div class="ligne"><span>{{ __('voadix.montant') }}</span><strong>{{ $m->prix($paiement->montant, $paiement->devise) }}</strong></div>
    @if ($paiement->reference_externe)<div class="ligne"><span>{{ __('voadix.transaction') }}</span><strong>{{ $paiement->reference_externe }}</strong></div>@endif
  </div>
  <div class="actions"><a class="bouton" href="{{ $m->whatsapp(__('voadix.paiement_message', ['reference' => $paiement->reference])) }}" target="_blank" rel="noopener">{{ __('voadix.ecrire') }}</a>
    @if ($facture)<a class="bouton second" href="{{ $m->lien('portail.factures.show', $facture->reference) }}">{{ __('voadix.compte.facture_voir') }}</a>
    @else<a class="bouton second" href="{{ $m->lien('home') }}">{{ __('voadix.accueil') }}</a>@endif</div>
</div></section>
@endsection
