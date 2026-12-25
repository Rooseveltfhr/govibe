@php
  $m = \App\Support\Marque::courante();
  $adresse = \App\Support\Marque::adresse($commande->service);
@endphp
@include('voadix._merci', [
    'texte' => __('voadix.merci_texte', ['email' => $commande->email]),
    'lignes' => array_filter([
        __('voadix.service') => $adresse ? __("voadix.pages.$adresse.menu") : $commande->service_libelle,
        __('voadix.offre') => $commande->plan?->traduit('nom', $m->langue) ?? $commande->plan_nom,
        __('voadix.facturation') => __('voadix.'.$commande->cycle),
        __('voadix.domaine') => $commande->domaine,
    ]),
    'recommencer' => null,
])
