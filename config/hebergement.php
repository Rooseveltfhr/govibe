<?php

use App\Hebergement\DirectAdmin;

return [

    /* Panneaux pris en charge. En ajouter un (cPanel…) se fait ici et dans une
       classe qui implémente PiloteServeur. */
    'pilotes' => ['directadmin' => DirectAdmin::class],

    /* Essais automatiques avant de confier la création à l'équipe. */
    'tentatives_max' => 6,

    /* Jours pendant lesquels le client peut lire son mot de passe chez nous. */
    'acces_jours' => 7,

    /*
    | Un serveur partagé livre lui-même le courrier des domaines qu'il héberge :
    | y créer « gmail.com » détournerait les messages que tous les clients de ce
    | serveur envoient à Gmail. Ces noms et leurs sous-domaines passent par
    | l'équipe.
    */
    'domaines_proteges' => [
        'govibeht.com', 'voadix.com', 'tagtoa.com',
        'gmail.com', 'googlemail.com', 'google.com', 'yahoo.com', 'yahoo.fr', 'ymail.com', 'outlook.com', 'outlook.fr',
        'hotmail.com', 'hotmail.fr', 'live.com', 'live.fr', 'msn.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com',
        'proton.me', 'protonmail.com', 'gmx.com', 'gmx.fr', 'mail.com', 'zoho.com', 'laposte.net', 'orange.fr',
        'facebook.com', 'whatsapp.com', 'paypal.com', 'apple.com', 'microsoft.com', 'amazon.com',
    ],
];
