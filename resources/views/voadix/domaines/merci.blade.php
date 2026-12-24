@include('voadix._merci', [
    'texte' => __('voadix.merci_domaine', ['nom' => $commande->nom, 'email' => $commande->email]),
    'lignes' => [__('voadix.domaine') => $commande->nom, __('voadix.duree') => __('voadix.mois_12')],
    'recommencer' => \App\Support\Marque::courante()->lien('domaines.commande', ['nom' => $commande->nom, 'type' => $commande->type]),
])
