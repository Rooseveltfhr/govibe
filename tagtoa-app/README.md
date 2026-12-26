# TAGTOA — application autonome

Hôte Laravel 13 du module `../Modules/Tagtoa` (le produit). Cette application ne contient
**que ce que l'ancien hôte Biztap fournissait** : connexion, inscription, mot de passe oublié,
rôles (`admin` = commerçant, `super_admin` = fondateur), isolation par `tenant_id`.
Tout le reste — pages publiques, back-office, paiements, menus, hôtel… — vient du module.

## Développer
```bash
cd tagtoa-app
composer install            # copie le module depuis ../Modules/Tagtoa (relancer `composer update tagtoa/tagtoa` après l'avoir modifié)
cp .env.example .env && php artisan key:generate
php artisan test
```

## Livrer — le paquet zip
```bash
tools/build-tagtoa-bundle.sh dist      # fabrique dist/tagtoa-bundle.zip (vendor inclus, sans outils de dev)
tools/smoke-tagtoa-bundle.sh dist/tagtoa-bundle.zip   # le dézippe, le migre, lui parle en HTTP
```
La CI (`.github/workflows/tagtoa-app.yml`) fait les deux sur chaque PR et publie le zip
(onglet *Actions* → l'exécution → *Artifacts* → `tagtoa-bundle`).

## Installer sur DirectAdmin (première fois)
Le zip contient deux dossiers qui vont **côte à côte** dans le dossier du domaine :

```
/home/admin/domains/tagtoa.com/
├── public_html/   ← le seul dossier visible depuis le web
└── tagtoa-app/    ← le code et vendor/ (jamais exposé)
```

1. **Gestionnaire de fichiers** → ouvrir `domains/tagtoa.com/` → *Upload* `tagtoa-bundle.zip` → *Extract*.
   Supprimer l'éventuel `public_html/index.html` d'attente.
2. **DirectAdmin → Gestion MySQL** : créer une base + un utilisateur (noter les 3 valeurs).
3. **DirectAdmin → Sélecteur de version PHP** du domaine : PHP **8.3 ou plus** (extensions : mbstring, openssl, pdo_mysql, tokenizer, xml, ctype, json, fileinfo, bcmath, curl, gd).
4. Terminal (SSH), dans `tagtoa-app/` :
   ```bash
   cp .env.example .env
   nano .env                      # DB_DATABASE / DB_USERNAME / DB_PASSWORD, MAIL_*
   php artisan key:generate --force
   php artisan migrate --force
   php artisan storage:link       # crée public_html/storage
   php artisan tagtoa:super-admin votre@email.com   # demande le mot de passe, caché
   php artisan config:cache && php artisan route:cache && php artisan view:cache
   chmod -R u+rwX storage bootstrap/cache
   ```
5. Ouvrir `https://tagtoa.com`.

**Mise à jour** : envoyer le nouveau zip, l'extraire PAR-DESSUS (le `.env` et `storage/` ne sont pas dans le zip,
donc intacts), puis `php artisan migrate --force && php artisan config:cache && php artisan route:cache && php artisan view:cache`.

**Planificateur** (réconciliation des paiements, sauvegardes) : cron DirectAdmin chaque minute →
`cd /home/admin/domains/tagtoa.com/tagtoa-app && php artisan schedule:run >> /dev/null 2>&1`

## Sécurité
- `.env` et le code sont hors de `public_html` ; le zip ne contient jamais de secret (la fabrication échoue sinon).
- `SESSION_SECURE_COOKIE=true` : exige HTTPS (Let's Encrypt dans DirectAdmin).
- Ne jamais lancer `php artisan` en `root` dans ce dossier (les fichiers créés deviendraient illisibles pour le serveur web) : utiliser l'utilisateur du domaine.

## Dette connue
- `simplesoftwareio/simple-qrcode` est abandonné : à remplacer (le module l'utilise via la façade `QrCode`).
- Pas encore : 2FA, vérification d'e-mail, pages légales réelles (F-2), tableau de bord administrateur dédié (S-4).
