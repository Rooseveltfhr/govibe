@extends('voadix.base')
@section('titre', $commande->reference.' | VOADIX')
@section('contenu')
@php $m = \App\Support\Marque::courante(); @endphp
<section class="bande"><div class="large fiche">
  <h1 style="font-size:2.2rem">{{ __($avertissement ? 'voadix.merci_attente' : 'voadix.merci_titre') }}</h1>
  @if ($avertissement)
    <div class="alerte" role="alert">{{ $avertissement }}</div>
    @if ($recommencer)<p>{{ __('voadix.merci_non_reserve') }} <a href="{{ $recommencer }}">{{ __('voadix.recommencer') }}</a></p>@endif
  @else
    <p>{{ $texte }}</p>
  @endif
  <div class="lignes">
    @foreach ([__('voadix.reference') => $commande->reference] + $lignes + [__('voadix.montant') => $m->prix($commande->montant_a_payer, $commande->devise_paiement)] as $libelle => $valeur)
      <div class="ligne"><span>{{ $libelle }}</span><strong>{{ $valeur }}</strong></div>
    @endforeach
  </div>
  <p class="note">{{ __('voadix.merci_espace') }}</p>
  <div class="actions"><a class="bouton" href="{{ $m->whatsapp(__('voadix.commande_message', ['reference' => $commande->reference])) }}" target="_blank" rel="noopener">{{ __('voadix.ecrire') }}</a>
    <a class="bouton second" href="{{ \App\Support\Marque::lienGovibe('portail.inscription') }}">{{ __('voadix.creer_compte') }}</a></div>
</div></section>
@endsection
