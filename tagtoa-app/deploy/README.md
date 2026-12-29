# TAGTOA — sandbox et production : mise en place et mises à jour

Deux sites **séparés**, une seule application, un seul outil de déploiement (`tagtoa-deploy`).

| | **Sandbox** | **Production** |
|---|---|---|
| Adresse | `sandbox.tagtoa.com` | `tagtoa.com` |
| Dossier du domaine | `/home/admin/domains/sandbox.tagtoa.com` | `/home/admin/domains/tagtoa.com` |
| Base MySQL | la sienne (jetable) | la sienne (vraies données) |
| `APP_ENV` | `staging` | `production` |
| E-mails | jamais envoyés (écrits dans les journaux) | envoyés |
| Accès | mot de passe + `noindex` | public |
| Reçoit | une pré-version `sandbox-<sha>` à chaque construction | uniquement une étiquette `vX.Y.Z` posée sur `main` |
| Mise à jour | automatique (cron, toutes les 5 min) | **à la main**, par une commande, après accord |

Les données de production ne sont **jamais** copiées dans le sandbox. Les clés de paiement du sandbox sont celles
de TEST de la passerelle ; elles se saisissent dans l'administration du sandbox (donc dans SA base), jamais dans
celle de la production.

## Comment une mise à jour arrive

```
branche de travail ──► PR ──► « TAGTOA release » (GitHub Actions)
                                │  construit le paquet, le teste (fumée + déploiement), le publie
                                ▼
            pré-version  sandbox-1a2b3c4   ──► le sandbox la prend seul (cron) ──► on essaie
                                │
                      accord du propriétaire
                                ▼
            étiquette v1.0.1 sur main      ──► le propriétaire lance « tagtoa-deploy release --tag v1.0.1 »
```

GitHub ne se connecte à aucun serveur : c'est le serveur qui **vient chercher** le paquet (jeton en lecture seule).

## Ce que fait `tagtoa-deploy release`, dans l'ordre

1. Verrou (un seul déploiement à la fois).
2. Télécharge le paquet et **vérifie sa somme sha256** (paquet tronqué ou modifié = refusé).
3. Le dépose dans `releases/<version>/` (rien n'est encore actif).
4. Vérifie que `shared/.env` correspond au serveur (`APP_ENV=production` sur la production, `staging` sur le sandbox ; `APP_DEBUG=false` en production). Une clé `APP_KEY` n'est jamais régénérée.
5. **Sauvegarde la base** (`tagtoa:backup-db`) — obligatoire en production : sans sauvegarde, pas de migration.
6. Migre la base, construit les caches.
7. **Pré-vol** : la nouvelle version sert de vraies requêtes (`/up`, `/login`) dans un processus à part. Si elle ne démarre pas, rien n'est activé.
8. **Bascule** d'un seul coup (changement du lien `current`) : aucune interruption, aucune page à moitié mise à jour.
9. Test de santé sur le site réel ; **retour arrière automatique** si le site ne répond pas.
10. Garde les 5 dernières versions (jamais l'active ni la précédente).

Si un déploiement échoue, la version active **n'a pas bougé**. Une version qui a échoué n'est pas retentée en boucle par le cron.

### Règle d'or des migrations
Le retour arrière remet l'ancien **code**, pas l'ancienne base. Donc une migration doit rester compatible avec la
version précédente : on **ajoute** une colonne/table (version N), on fait utiliser la nouvelle structure, et ce n'est
qu'à la version N+1 qu'on retire l'ancienne. Jamais « renommer » ou « supprimer » en une seule étape.

## Installation (une seule fois par site)

### A. Sandbox — `sandbox.tagtoa.com`

1. **DNS** : un enregistrement `A` `sandbox` → `135.126.195.212` (comme `tagtoa.com`).
2. **DirectAdmin** (utilisateur `admin`) → *Configuration du compte → Domain Setup → Ajouter un domaine* : `sandbox.tagtoa.com` **comme domaine à part entière** (pas comme sous-domaine : un sous-domaine DirectAdmin vivrait *dans* le dossier web de `tagtoa.com`). Activer SSL (Let's Encrypt) et PHP 8.3.
3. **MySQL** → créer une base et un utilisateur **propres au sandbox** (jamais ceux de la production).
4. **Dossier des outils** (File Manager ou terminal, utilisateur `admin`) dans `/home/admin/domains/sandbox.tagtoa.com/` :
   - `deploy.conf` :
     ```bash
     TAGTOA_ENV=sandbox
     PHP=/usr/local/php83/bin/php          # le binaire PHP 8.3 de DirectAdmin
     GITHUB_REPO=rooseveltfhr/govibe
     TOKEN_FILE=/home/admin/domains/sandbox.tagtoa.com/.github-token
     ```
   - `bin/tagtoa-deploy` : le fichier `tagtoa-app/deploy/tagtoa-deploy.sh` du paquet (copié une fois ; chaque déploiement le met ensuite à jour tout seul), puis `chmod 755 bin/tagtoa-deploy`.
5. **Jeton GitHub en lecture seule** : GitHub → *Settings → Developer settings → Fine-grained tokens* → dépôt `govibe` seulement, permission **Contents : Read-only**, durée 1 an. Le coller dans le fichier `.github-token` (`chmod 600`). **Ne le collez jamais dans une conversation.**
6. **Première installation** (terminal, utilisateur `admin`, pas root) :
   ```bash
   cd /home/admin/domains/sandbox.tagtoa.com
   bin/tagtoa-deploy release          # télécharge la dernière pré-version sandbox
   ```
   Il pose les questions une fois (base, adresse du site, accès au sandbox, e-mail du fondateur) ; les mots de passe sont saisis cachés. Pas de connexion au terminal possible ? Déposer le zip dans le File Manager et lancer `bin/tagtoa-deploy release --zip /chemin/tagtoa-bundle.zip`.
7. **Mises à jour automatiques** : DirectAdmin → *Cron Jobs* → toutes les 5 minutes :
   ```
   */5 * * * * /home/admin/domains/sandbox.tagtoa.com/bin/tagtoa-deploy release >> /home/admin/domains/sandbox.tagtoa.com/cron.log 2>&1
   ```
   Sans nouvelle pré-version, la commande répond « déjà à jour » et ne fait rien.

### B. Production — `tagtoa.com`

Mêmes étapes, avec :
- `deploy.conf` : `TAGTOA_ENV=production` (même dépôt, même jeton en lecture seule, `TOKEN_FILE` du domaine de production).
- Une base de production **distincte**, `APP_ENV=production` (le script refuse un `.env` de sandbox).
- **Pas de cron** de déploiement. Une mise à jour = une commande, lancée par vous :
  ```bash
  cd /home/admin/domains/tagtoa.com
  bin/tagtoa-deploy release --tag v1.0.1
  ```
- Tâches planifiées de l'application (sauvegardes, rapprochement des paiements) : voir `Modules/Tagtoa/DEPLOY.md`.

## Publier

| Je veux… | Je fais… |
|---|---|
| Essayer une modification sur le sandbox | Elle part automatiquement quand la branche `sandbox` avance, ou : GitHub → *Actions → TAGTOA release → Run workflow* sur la branche voulue. Le sandbox la prend en ≤ 5 min. |
| Mettre en production | Créer l'étiquette `vX.Y.Z` **sur `main`** (GitHub → *Releases → Draft a new release → Create new tag*). Le workflow publie le paquet ; puis, sur le serveur : `bin/tagtoa-deploy release --tag vX.Y.Z`. Une étiquette qui n'est pas sur `main` est refusée. |
| Revenir en arrière | `bin/tagtoa-deploy rollback` (une commande, quelques secondes). |
| Voir l'état | `bin/tagtoa-deploy status` ; journal : `deploy.log` dans le dossier du domaine. |

## Si quelque chose ne va pas

| Message | Cause probable | Que faire |
|---|---|---|
| `ne pas lancer en root` | Connecté en root | Se connecter avec `admin`. |
| `GITHUB_REPO et TOKEN_FILE … requis` | `deploy.conf` incomplet / jeton absent | Compléter, ou utiliser `--zip`. |
| `GitHub ne répond pas` | Jeton expiré ou réseau | Recréer le jeton (lecture seule) ; tester `curl -I https://api.github.com`. |
| `somme de contrôle INVALIDE` | Téléchargement coupé ou paquet modifié | Relancer ; si ça persiste, ne **pas** forcer : prévenir. |
| `APP_ENV=… mais ce serveur est …` | Mauvais `.env` sur ce serveur | Corriger `shared/.env` ; rien n'a été modifié. |
| `sauvegarde … ÉCHOUÉE` | `mysqldump` indisponible, disque plein | Corriger ; **ne pas** désactiver la sauvegarde en production. |
| `migration ÉCHOUÉE` | Erreur SQL | La version active tourne toujours ; le message donne la dernière sauvegarde. Corriger la migration et republier. |
| `pré-vol ÉCHOUÉ` | La nouvelle version ne démarre pas | Rien n'est activé ; voir `shared/storage/logs`. |
| `RETOUR ARRIÈRE effectué` | Le site ne répondait pas après la bascule | L'ancienne version est revenue ; voir les journaux de la version refusée. |

## Limites connues
- Le retour arrière ne restaure pas la base (voir la règle d'or). Restauration de la base : sauvegardes dans `shared/storage/app/backups/` (voir `Modules/Tagtoa/DEPLOY.md`).
- Le premier déploiement d'un site n'a pas de version précédente : en cas de panne il n'y a rien vers quoi revenir.
- Un utilisateur dont l'onglet est ouvert pendant une mise à jour peut devoir le recharger (les sessions, elles, sont conservées).
