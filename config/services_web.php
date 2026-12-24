<?php

/*
| Le menu des services et leurs pages. Ajouter un service se fait ici : son
| entrée de menu, son adresse, sa page et son choix dans l'ERP suivent.
|
| Les offres et les prix n'y sont pas : ils se publient dans l'ERP. Un service
| sans offre publiée propose un devis. « bientot » : le service n'existe pas
| encore ; la mention disparaît dès qu'une première offre est publiée.
|
| « hors_menu » : vendu et servi à son adresse, mais absent du menu GOVIBE.
| « domaine_requis » : la commande n'est pas exécutable sans nom de domaine.
*/
return [
    'familles' => [
        'sites' => [
            'icone' => 'fa-window-maximize',
            'nom' => ['fr' => 'Site web', 'en' => 'Website', 'cr' => 'Sit wèb', 'es' => 'Sitio web'],
            'liens' => [
                [
                    'service' => 'site_ia',
                    'segment' => 'site-web-ia',
                    'icone' => 'fa-wand-magic-sparkles',
                    'nom' => ['fr' => 'Créer mon site avec l\'IA', 'en' => 'Build website with AI', 'cr' => 'Kreye sit mwen ak AI', 'es' => 'Crear mi sitio con IA'],
                    'bientot' => true,
                    'domaine_requis' => false,
                    'titre' => 'Décrivez votre activité, l\'IA prépare votre site',
                    'accroche' => 'Vous répondez à quelques questions, l\'IA propose les pages et les textes, vous corrigez et vous publiez.',
                    'points' => [
                        ['icone' => 'fa-comments', 'titre' => 'Quelques questions suffisent', 'texte' => 'Votre activité, vos services, vos coordonnées : c\'est le point de départ.'],
                        ['icone' => 'fa-pen', 'titre' => 'Vous gardez la main', 'texte' => 'Chaque texte et chaque image se modifie avant la publication.'],
                    ],
                ],
                [
                    'service' => 'site_web',
                    'segment' => 'sites-web',
                    'icone' => 'fa-user-tie',
                    'nom' => ['fr' => 'Site web avec un expert', 'en' => 'Website with an expert', 'cr' => 'Sit wèb ak yon ekspè', 'es' => 'Sitio web con un experto'],
                ],
                [
                    'service' => 'boutique',
                    'segment' => 'boutique-en-ligne',
                    'icone' => 'fa-store',
                    'nom' => ['fr' => 'Boutique en ligne', 'en' => 'Online store builder', 'cr' => 'Boutik anliy', 'es' => 'Tienda en línea'],
                    'domaine_requis' => false,
                    'titre' => 'Vendez en ligne, encaissez en Haïti',
                    'accroche' => 'Votre catalogue, votre panier et vos moyens de paiement dans une boutique à votre nom.',
                    'points' => [
                        ['icone' => 'fa-boxes-stacked', 'titre' => 'Votre catalogue', 'texte' => 'Produits, photos, prix et stock dans un seul endroit.'],
                        ['icone' => 'fa-money-bill-wave', 'titre' => 'Paiements locaux', 'texte' => 'Les moyens de paiement que vos clients utilisent déjà.'],
                    ],
                ],
                [
                    'service' => 'site_libre',
                    'segment' => 'creer-mon-site',
                    'icone' => 'fa-puzzle-piece',
                    'nom' => ['fr' => 'Créer mon site moi-même', 'en' => 'Build it yourself', 'cr' => 'Bati sit mwen poukont mwen', 'es' => 'Crear mi sitio yo mismo'],
                    'bientot' => true,
                    'domaine_requis' => false,
                    'titre' => 'Construisez votre site vous-même',
                    'accroche' => 'Un modèle, des blocs à déplacer, vos textes et vos photos : sans écrire de code.',
                    'points' => [
                        ['icone' => 'fa-table-cells-large', 'titre' => 'Partir d\'un modèle', 'texte' => 'Une mise en page prête, que vous adaptez à votre activité.'],
                        ['icone' => 'fa-mobile-screen', 'titre' => 'Lisible sur téléphone', 'texte' => 'Les pages s\'adaptent à l\'écran de vos visiteurs.'],
                    ],
                ],
                [
                    'service' => 'projet',
                    'segment' => 'projet-sur-mesure',
                    'icone' => 'fa-people-group',
                    'nom' => ['fr' => 'Projet avec notre équipe', 'en' => 'Project with our team', 'cr' => 'Pwojè ak ekip nou an', 'es' => 'Proyecto con nuestro equipo'],
                    'domaine_requis' => false,
                    'titre' => 'Votre projet, construit avec notre équipe',
                    'accroche' => 'Une plateforme, une application ou un outil interne : nous étudions votre besoin, puis nous le construisons avec vous.',
                    'points' => [
                        ['icone' => 'fa-clipboard-list', 'titre' => 'Un besoin écrit d\'abord', 'texte' => 'Vous validez ce qui sera livré avant le début du travail.'],
                        ['icone' => 'fa-code', 'titre' => 'Une équipe technique', 'texte' => 'Conception, développement et mise en ligne au même endroit.'],
                    ],
                ],
                [
                    'service' => 'maintenance',
                    'segment' => 'gestion-de-site',
                    'hors_menu' => true,
                    'icone' => 'fa-screwdriver-wrench',
                    'nom' => ['fr' => 'Gestion et maintenance de site', 'en' => 'Website management', 'cr' => 'Jesyon ak antretyen sit', 'es' => 'Gestión y mantenimiento web'],
                    'domaine_requis' => true,
                    'titre' => 'Votre site suivi par une équipe',
                    'accroche' => 'Mises à jour, corrections et changements de contenu, sans que vous ayez à y toucher.',
                    'points' => [
                        ['icone' => 'fa-rotate', 'titre' => 'Mises à jour', 'texte' => 'Le site et ses extensions restent à jour.'],
                        ['icone' => 'fa-pen', 'titre' => 'Changements de contenu', 'texte' => 'Vous envoyez le texte ou la photo, nous publions.'],
                    ],
                ],
                [
                    'service' => 'saas',
                    'segment' => 'logiciels-entreprise',
                    'hors_menu' => true,
                    'icone' => 'fa-layer-group',
                    'nom' => ['fr' => 'SaaS et services digitaux', 'en' => 'SaaS & digital services', 'cr' => 'SaaS ak sèvis dijital', 'es' => 'SaaS y servicios digitales'],
                    'domaine_requis' => false,
                    'titre' => 'Des outils en ligne pour votre entreprise',
                    'accroche' => 'Nous choisissons, installons et relions les logiciels dont votre équipe a besoin.',
                    'points' => [
                        ['icone' => 'fa-diagram-project', 'titre' => 'Reliés entre eux', 'texte' => 'Vos outils partagent leurs données.'],
                        ['icone' => 'fa-code', 'titre' => 'Construits au besoin', 'texte' => 'Quand aucun logiciel ne convient, nous le développons.'],
                    ],
                ],
            ],
        ],
        'hebergement' => [
            'icone' => 'fa-server',
            'nom' => ['fr' => 'Hébergement', 'en' => 'Hosting', 'cr' => 'Ebèjman', 'es' => 'Alojamiento'],
            'liens' => [
                [
                    'service' => 'hebergement',
                    'segment' => 'hebergement',
                    'icone' => 'fa-globe',
                    'nom' => ['fr' => 'Hébergement web', 'en' => 'Web hosting', 'cr' => 'Ebèjman wèb', 'es' => 'Alojamiento web'],
                ],
                [
                    'service' => 'wordpress',
                    'segment' => 'hebergement-wordpress',
                    'icone' => 'fa-w',
                    'nom' => ['fr' => 'Hébergement WordPress', 'en' => 'WordPress hosting', 'cr' => 'Ebèjman WordPress', 'es' => 'Alojamiento WordPress'],
                    'domaine_requis' => true,
                    'titre' => 'Un hébergement réglé pour WordPress',
                    'accroche' => 'WordPress installé et entretenu, pour que vous n\'ayez qu\'à publier.',
                    'points' => [
                        ['icone' => 'fa-download', 'titre' => 'WordPress installé', 'texte' => 'Vous recevez vos accès, prêt à publier.'],
                        ['icone' => 'fa-right-left', 'titre' => 'Reprise de votre site', 'texte' => 'Un site WordPress existant peut être transféré.'],
                    ],
                ],
                [
                    'service' => 'vps',
                    'segment' => 'vps',
                    'icone' => 'fa-microchip',
                    'nom' => ['fr' => 'Serveur VPS', 'en' => 'VPS', 'cr' => 'Sèvè VPS', 'es' => 'Servidor VPS'],
                    'domaine_requis' => false,
                    'titre' => 'Un serveur virtuel à vous',
                    'accroche' => 'Des ressources réservées et un accès complet, pour une application qu\'un hébergement partagé ne suffit plus à porter.',
                    'points' => [
                        ['icone' => 'fa-terminal', 'titre' => 'Accès complet', 'texte' => 'Vous installez ce dont votre application a besoin.'],
                        ['icone' => 'fa-up-right-and-down-left-from-center', 'titre' => 'Évolutif', 'texte' => 'L\'offre change quand votre besoin change.'],
                    ],
                ],
                [
                    'service' => 'serveur_dedie',
                    'segment' => 'serveur-dedie',
                    'icone' => 'fa-hard-drive',
                    'nom' => ['fr' => 'Serveur dédié', 'en' => 'Dedicated server', 'cr' => 'Sèvè dedye', 'es' => 'Servidor dedicado'],
                    'domaine_requis' => false,
                    'titre' => 'Une machine entière pour votre activité',
                    'accroche' => 'Un serveur physique que vous ne partagez avec personne, pour les charges lourdes et les données sensibles.',
                    'points' => [
                        ['icone' => 'fa-server', 'titre' => 'Une machine à vous', 'texte' => 'Aucun autre client sur le même serveur.'],
                        ['icone' => 'fa-headset', 'titre' => 'Choisi avec vous', 'texte' => 'La configuration est définie selon votre usage.'],
                    ],
                ],
                [
                    'service' => 'stockage',
                    'segment' => 'stockage',
                    'icone' => 'fa-database',
                    'nom' => ['fr' => 'Stockage', 'en' => 'Storage', 'cr' => 'Estokaj', 'es' => 'Almacenamiento'],
                    'domaine_requis' => false,
                    'titre' => 'De l\'espace pour vos fichiers et vos sauvegardes',
                    'accroche' => 'Un espace en ligne séparé de votre ordinateur et de votre serveur.',
                    'points' => [
                        ['icone' => 'fa-clock-rotate-left', 'titre' => 'Pour vos sauvegardes', 'texte' => 'Une copie ailleurs que sur la machine qui peut tomber en panne.'],
                        ['icone' => 'fa-folder-open', 'titre' => 'Pour vos fichiers', 'texte' => 'Documents, photos et archives accessibles en ligne.'],
                    ],
                ],
                [
                    'service' => 'revendeur',
                    'segment' => 'hebergement-revendeur',
                    'icone' => 'fa-handshake',
                    'nom' => ['fr' => 'Revendeur', 'en' => 'Reseller hosting', 'cr' => 'Revandè', 'es' => 'Revendedor'],
                    'domaine_requis' => false,
                    'titre' => 'Vendez de l\'hébergement à vos clients',
                    'accroche' => 'Pour les agences et les indépendants : hébergez plusieurs clients, à votre nom et à vos prix.',
                    'points' => [
                        ['icone' => 'fa-users', 'titre' => 'Plusieurs clients', 'texte' => 'Chaque client a son propre espace.'],
                        ['icone' => 'fa-tags', 'titre' => 'Vos prix', 'texte' => 'Vous fixez ce que vous facturez.'],
                    ],
                ],
                [
                    'service' => 'cloud',
                    'segment' => 'serveur-cloud',
                    'hors_menu' => true,
                    'icone' => 'fa-cloud',
                    'nom' => ['fr' => 'Serveur cloud', 'en' => 'Cloud server', 'cr' => 'Sèvè cloud', 'es' => 'Servidor en la nube'],
                    'domaine_requis' => false,
                    'titre' => 'Un serveur cloud pour une charge qui varie',
                    'accroche' => 'Une capacité qui s\'ajuste quand votre activité change.',
                    'points' => [
                        ['icone' => 'fa-up-right-and-down-left-from-center', 'titre' => 'Ajustable', 'texte' => 'La capacité change sans refaire votre installation.'],
                        ['icone' => 'fa-headset', 'titre' => 'Dimensionné avec vous', 'texte' => 'Nous partons de votre application et de son trafic.'],
                    ],
                ],
                [
                    'service' => 'sauvegarde',
                    'segment' => 'sauvegarde',
                    'hors_menu' => true,
                    'icone' => 'fa-clock-rotate-left',
                    'nom' => ['fr' => 'Sauvegarde', 'en' => 'Backup', 'cr' => 'Sovgad', 'es' => 'Copias de seguridad'],
                    'domaine_requis' => true,
                    'titre' => 'Une copie de votre site, ailleurs',
                    'accroche' => 'Si une mise à jour ou une erreur casse votre site, une copie permet de le remettre en ligne.',
                    'points' => [
                        ['icone' => 'fa-copy', 'titre' => 'Copie séparée', 'texte' => 'Elle ne disparaît pas avec le serveur.'],
                        ['icone' => 'fa-rotate-left', 'titre' => 'Restauration', 'texte' => 'Notre équipe remet la copie en place avec vous.'],
                    ],
                ],
                [
                    'service' => 'securite',
                    'segment' => 'securite-web',
                    'hors_menu' => true,
                    'icone' => 'fa-shield-halved',
                    'nom' => ['fr' => 'Sécurité', 'en' => 'Website security', 'cr' => 'Sekirite', 'es' => 'Seguridad web'],
                    'domaine_requis' => true,
                    'titre' => 'Votre site protégé et surveillé',
                    'accroche' => 'Nous fermons les accès inutiles et corrigeons ce qui expose votre site.',
                    'points' => [
                        ['icone' => 'fa-magnifying-glass', 'titre' => 'Contrôle du site', 'texte' => 'Nous vérifions ce qui est exposé et ce qui est dépassé.'],
                        ['icone' => 'fa-broom', 'titre' => 'Nettoyage', 'texte' => 'Un site infecté est nettoyé avant sa remise en ligne.'],
                    ],
                ],
            ],
        ],
        'domaines' => [
            'icone' => 'fa-globe',
            'nom' => ['fr' => 'Domaines', 'en' => 'Domains', 'cr' => 'Domèn', 'es' => 'Dominios'],
            'liens' => [
                [
                    'service' => 'domaine',
                    'segment' => 'domaines',
                    'route' => 'domaines.recherche',
                    'icone' => 'fa-magnifying-glass',
                    'nom' => ['fr' => 'Rechercher un domaine', 'en' => 'Search domains', 'cr' => 'Chèche yon domèn', 'es' => 'Buscar dominios'],
                ],
                [
                    'route' => 'domaines.transfert',
                    'icone' => 'fa-right-left',
                    'nom' => ['fr' => 'Transférer un domaine', 'en' => 'Transfer domains', 'cr' => 'Transfere yon domèn', 'es' => 'Transferir dominios'],
                ],
                [
                    'service' => 'marche_domaines',
                    'segment' => 'marche-des-domaines',
                    'icone' => 'fa-shop',
                    'nom' => ['fr' => 'Marché des domaines', 'en' => 'Domains market', 'cr' => 'Mache domèn', 'es' => 'Mercado de dominios'],
                    'bientot' => true,
                    'domaine_requis' => false,
                    'titre' => 'Achetez et revendez des noms de domaine',
                    'accroche' => 'Les noms que leurs propriétaires mettent en vente, réunis au même endroit.',
                    'points' => [
                        ['icone' => 'fa-tag', 'titre' => 'Vendre un nom', 'texte' => 'Vous avez un domaine que vous n\'utilisez plus ? Parlez-nous-en.'],
                        ['icone' => 'fa-magnifying-glass', 'titre' => 'Trouver un nom déjà pris', 'texte' => 'Dites-nous lequel : nous vous dirons s\'il est à vendre.'],
                    ],
                ],
                [
                    'service' => 'dns_premium',
                    'segment' => 'dns-premium',
                    'icone' => 'fa-bolt',
                    'nom' => ['fr' => 'DNS premium', 'en' => 'Premium DNS', 'cr' => 'DNS premyòm', 'es' => 'DNS premium'],
                    'domaine_requis' => true,
                    'titre' => 'DNS premium pour votre domaine',
                    'accroche' => 'Un service DNS séparé pour le nom qui porte votre site et vos e-mails.',
                    'points' => [
                        ['icone' => 'fa-network-wired', 'titre' => 'Pour un domaine existant', 'texte' => 'Votre nom reste où il est enregistré.'],
                        ['icone' => 'fa-headset', 'titre' => 'Configuré avec vous', 'texte' => 'Notre équipe reprend vos réglages actuels.'],
                    ],
                ],
                [
                    'service' => 'ssl',
                    'segment' => 'certificat-ssl',
                    'icone' => 'fa-lock',
                    'nom' => ['fr' => 'Certificat SSL', 'en' => 'SSL certificate', 'cr' => 'Sètifika SSL', 'es' => 'Certificado SSL'],
                    'domaine_requis' => true,
                    'titre' => 'Le cadenas sur votre site',
                    'accroche' => 'Un certificat SSL chiffre les échanges entre votre site et vos visiteurs.',
                    'points' => [
                        ['icone' => 'fa-lock', 'titre' => 'Site en https', 'texte' => 'Les navigateurs n\'affichent plus « non sécurisé ».'],
                        ['icone' => 'fa-circle-check', 'titre' => 'Installé pour vous', 'texte' => 'Notre équipe met le certificat en place.'],
                    ],
                ],
            ],
        ],
        'email' => [
            'icone' => 'fa-envelope',
            'nom' => ['fr' => 'E-mail pro', 'en' => 'Business email', 'cr' => 'Imèl pwo', 'es' => 'Correo pro'],
            'liens' => [
                [
                    'service' => 'email_pro',
                    'segment' => 'email-professionnel',
                    'icone' => 'fa-envelope-open-text',
                    'nom' => ['fr' => 'E-mail professionnel', 'en' => 'Business email', 'cr' => 'Imèl pwofesyonèl', 'es' => 'Correo empresarial'],
                    'domaine_requis' => true,
                    'titre' => 'Des adresses e-mail à votre nom de domaine',
                    'accroche' => 'contact@votre-entreprise inspire plus confiance qu\'une adresse gratuite.',
                    'points' => [
                        ['icone' => 'fa-id-badge', 'titre' => 'À votre nom', 'texte' => 'Une adresse par personne ou par service de votre entreprise.'],
                        ['icone' => 'fa-mobile-screen', 'titre' => 'Sur vos appareils', 'texte' => 'Sur votre téléphone et votre ordinateur.'],
                    ],
                ],
                [
                    'service' => 'email_notifications',
                    'segment' => 'envoi-de-notifications',
                    'icone' => 'fa-paper-plane',
                    'nom' => ['fr' => 'Envoi de notifications', 'en' => 'Email notifications', 'cr' => 'Voye notifikasyon pa imèl', 'es' => 'Envío de notificaciones'],
                    'domaine_requis' => true,
                    'titre' => 'Les e-mails automatiques de votre application',
                    'accroche' => 'Confirmations de commande, reçus, codes et rappels envoyés depuis votre site ou votre application.',
                    'points' => [
                        ['icone' => 'fa-plug', 'titre' => 'Relié à votre application', 'texte' => 'Notre équipe vous aide à le brancher.'],
                        ['icone' => 'fa-at', 'titre' => 'Depuis votre domaine', 'texte' => 'Vos clients reconnaissent l\'expéditeur.'],
                    ],
                ],
            ],
        ],
    ],
];
