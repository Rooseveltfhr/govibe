<?php

/*
| VOADIX : la marque qui vend l'infrastructure (hébergement, serveurs,
| domaines, sites, e-mail). Même application, même ERP et mêmes paiements que
| GOVIBE ; seuls le domaine, l'habillage et les langues changent.
|
| Les textes sont dans lang/{en,fr,es}/voadix.php ; les offres et les prix se
| publient dans l'ERP.
*/
return [
    // Vide : le site n'existe pas et rien ne change pour GOVIBE. À renseigner
    // une fois que le domaine pointe sur ce serveur et a son certificat.
    'domaine' => env('VOADIX_DOMAINE'),

    'whatsapp' => env('VOADIX_WHATSAPP') ?: env('GOVIBE_WHATSAPP', '50933988754'),
    'email' => env('VOADIX_EMAIL'),

    // La première est servie sans préfixe d'adresse.
    'langues' => ['en' => 'English', 'fr' => 'Français', 'es' => 'Español'],

    // Adresse de la page => service du catalogue (config/services_web.php).
    'familles' => [
        'hosting' => ['web-hosting' => 'hebergement', 'wordpress-hosting' => 'wordpress', 'reseller-hosting' => 'revendeur'],
        'servers' => ['vps' => 'vps', 'cloud-server' => 'cloud', 'storage' => 'stockage'],
        'domains' => ['domains' => 'domaine'],
        'websites' => ['website-builder' => 'site_ia', 'website-management' => 'maintenance'],
        'security' => ['business-email' => 'email_pro', 'ssl' => 'ssl', 'backup' => 'sauvegarde', 'website-security' => 'securite'],
        'business' => ['saas' => 'saas'],
    ],
];
