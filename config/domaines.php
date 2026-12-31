<?php

use App\Domaines\Registraires\Manuel;
use App\Domaines\Registraires\NameCom;

return [

    /*
    | Registraires disponibles. En ajouter un (Openprovider, OpenSRS…) se fait
    | ici et dans une classe qui implémente RegistrairePilote : ni la commande,
    | ni le portail, ni l'ERP ne sont retouchés.
    */
    'pilotes' => [
        NameCom::class,
        Manuel::class,
    ],

    'namecom' => [
        'base_test' => env('NAMECOM_BASE_TEST', 'https://api.dev.name.com'),
        'base_production' => env('NAMECOM_BASE_PRODUCTION', 'https://api.name.com'),
    ],

    /*
    | Un registraire en mode test « enregistre » des domaines qui n'existent
    | pas. Le proposer au public ferait payer de vrais clients pour rien : la
    | boutique reste donc fermée en test, sauf demande explicite (préproduction).
    */
    'vente_en_test' => (bool) env('DOMAINES_VENTE_EN_TEST', false),

    /*
    | Le registraire limite le compte à 3 000 appels par heure. La recherche
    | publique n'en consomme qu'une partie : le reste est réservé aux achats et
    | aux renouvellements, qu'un robot sur la recherche ne doit pas bloquer.
    */
    'recherches_par_heure' => (int) env('DOMAINES_RECHERCHES_PAR_HEURE', 1500),

    /* Tentatives automatiques avant de confier la commande à un agent. */
    'tentatives_max' => 6,

    /* Une commande jamais réglée est annulée au bout de ce délai. */
    'expiration_impayee_heures' => 72,

    /* Jours avant l'échéance où le client est relancé. */
    'rappels_jours' => [60, 30, 14, 7, 1],

    /* Où préviennent les commandes bloquées. Vide : l'adresse d'expédition. */
    'email_alertes' => env('DOMAINES_EMAIL_ALERTES'),

    /*
    | Extensions que ce module ne sait pas vendre correctement : « .ai » impose
    | deux ans au minimum, alors que l'offre est facturée pour douze mois.
    */
    'extensions_exclues' => ['ai'],

    /* Pays du plan de numérotation nord-américain : indicatif 1, dix chiffres. */
    'pays_indicatif_1' => ['US', 'CA', 'DO', 'PR', 'BS', 'JM', 'BB', 'TT', 'TC'],

    /* Un transfert plus long que cela est confié à l'équipe. */
    'transfert_jours_max' => 21,

    /* Pays proposés pour le titulaire (ISO 3166-1 alpha-2). */
    'pays' => [
        'HT' => 'Haïti', 'DO' => 'République dominicaine', 'US' => 'États-Unis', 'CA' => 'Canada',
        'FR' => 'France', 'GP' => 'Guadeloupe', 'MQ' => 'Martinique', 'GF' => 'Guyane française',
        'BS' => 'Bahamas', 'JM' => 'Jamaïque', 'CU' => 'Cuba', 'PR' => 'Porto Rico',
        'TC' => 'Îles Turques-et-Caïques', 'BB' => 'Barbade', 'TT' => 'Trinité-et-Tobago',
        'CL' => 'Chili', 'BR' => 'Brésil', 'MX' => 'Mexique', 'PA' => 'Panama', 'CO' => 'Colombie',
        'BE' => 'Belgique', 'CH' => 'Suisse', 'ES' => 'Espagne', 'GB' => 'Royaume-Uni', 'DE' => 'Allemagne',
        'SN' => 'Sénégal', 'CI' => 'Côte d\'Ivoire', 'BJ' => 'Bénin',
    ],
];
