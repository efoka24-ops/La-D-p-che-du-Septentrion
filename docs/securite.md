# Sécurité, sauvegardes et tenue en charge (T102, T056)

Revue faite le 2026-12-25 sur la branche `001-journal-plateforme`, d'après OWASP ASVS 4.0 niveau 2. Elle porte sur le code, la configuration Apache et le site en ligne (http://ladepeche.trugroup.cm).

## 1. Ce qui reste à faire avant l'ouverture

| # | Point | Gravité | Qui |
|---|---|---|---|
| 1 | **Pas de HTTPS.** Mots de passe, codes SMS et cookie de session circulent en clair. Le cookie n'a pas l'attribut `Secure`. | **Bloquant** (ASVS V9.1) | TRU GROUP : activer le certificat Let's Encrypt du sous-domaine dans cPanel Camoo, puis passer `APP_URL` en `https://` dans le `.env` du serveur. Le cookie devient alors `Secure` tout seul. Ajouter ensuite la redirection HTTP → HTTPS et l'en-tête HSTS (voir § 5). |
| 2 | **Cron non configuré.** Sans lui : pas de sauvegarde de nuit, pas de publication programmée, pas de « Les plus lus » ni de mesure d'audience. | **Bloquant** | TRU GROUP : dans cPanel, tâche chaque minute `php /home/trugro9159/ladepeche/bin/cron.php`. |
| 3 | **Pas de code SMS à la connexion** (décision du porteur, 2026-12-26) : e-mail et mot de passe seulement, pour tous les rôles. Un mot de passe volé suffit donc à ouvrir un compte qui publie ou administre. | Élevée (risque accepté) | Pour le remettre : clé `TEEEOTP_API_KEY` et `LOGIN_SMS_CODE=1` dans le `.env` du serveur. |
| 4 | **Mots de passe collés dans la conversation de développement** (FTP, MySQL, boîte e-mail). | Élevée | TRU GROUP : les changer dans cPanel, puis mettre à jour `.env.production` (poste de déploiement) et le `.env` du serveur. |
| 5 | **FTP sans chiffrement** pour le déploiement. | Moyenne | Activer FTPS chez Camoo si possible. Le paramètre est déjà prévu dans `infra/deploy.ps1`. |
| 6 | **Contenu « [Démo] » en ligne.** | Moyenne | Le retirer avant l'ouverture : `POST /_deploy/demo` avec `step=purge` et le jeton de déploiement. |
| 7 | **Sauvegardes hors site.** Les sauvegardes restent sur le même serveur. | Moyenne | Récupérer chaque semaine le dernier fichier de `storage/sauvegardes/` par FTP, ou activer les sauvegardes automatiques de Camoo. |

## 2. Contrôles vérifiés (conformes)

**Authentification et sessions (V2, V3)**
- Mots de passe hachés en Argon2id, 12 caractères au moins.
- Compte bloqué après 5 échecs ; message d'erreur générique (on ne sait pas si l'e-mail existe).
- Code SMS à chaque connexion pour les rôles qui publient, paient ou administrent : 3 essais par code, délai d'expiration, 10 codes de secours à usage unique.
- Nouvel identifiant de session à la connexion ; session fermée après 4 h d'inactivité.
- Cookie `HttpOnly`, `SameSite=Lax`, mode strict des sessions. Aucun cookie sur les pages publiques.
- Invitations et jetons d'installation : stockés hachés, usage unique, 72 h pour les invitations.

**Contrôle d'accès (V4)**
- Permissions vérifiées côté serveur sur chaque route du back-office.
- Séparation des rôles :
  - l'administrateur et le commercial n'ont aucun accès éditorial ;
  - un compte de la rédaction ne peut pas être administrateur ;
  - seule l'installation peut inviter le premier administrateur.
- Pages des jalons non livrés (V2, V3) : 404.

**Validation et encodage (V5)**
- Requêtes SQL préparées. Les seuls morceaux insérés dans le texte SQL sont des noms de colonnes tirés d'une liste fixe (langue `fr`/`en`, champs autorisés) ou des entiers convertis.
- Twig échappe tout par défaut. Les seules sorties brutes sont :
  - le corps d'article, nettoyé par HTML Purifier ;
  - les blocs JSON-LD et JSON de l'éditeur, encodés avec `JSON_HEX_TAG`.
- Saisies des lecteurs (commentaires, droit de réponse, noms) gardées en texte brut, liens non cliquables, longueur bornée.
- Images ré-encodées par GD à l'import, ce qui retire toute charge cachée. Vidéos et sons refusés (liens externes seulement).

**Protection des requêtes (V4.2, V13)**
- Jeton CSRF sur tous les formulaires.
- Exemptions : `/_deploy/` (jeton dans l'en-tête, comparé avec `hash_equals`), les webhooks (signature) et les liens de désabonnement des lettres.

**Configuration (V14)**
- Pas de détail d'erreur affiché en production.
- `.env`, `composer.*`, `storage/` et `vendor/` inaccessibles depuis le web (403 ou 404, vérifié en ligne).
- En-têtes : `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, et depuis cette revue une **politique de sécurité de contenu** minimale (`object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'`).

**Journalisation (V7)**
- Journal d'audit des connexions, des changements de rôles et des actions éditoriales, sans corps de texte.

## 3. Sauvegardes

- **Quoi** : toute la base, table par table, dans un fichier compressé `storage/sauvegardes/dds-AAAAMMJJ-HHMM.jsonl.gz`, hors du dossier web. Les **14 derniers** sont gardés (`BACKUP_KEEP`).
- **Quand** :
  - chaque nuit à 1 h 30, une fois le cron en place ;
  - automatiquement avant toute migration lancée par un déploiement ;
  - à la demande : `POST /_deploy/backup` avec l'en-tête `X-Deploy-Token`.
- **Images** : `storage/media` n'est pas dans ce fichier. Elles sont couvertes par les sauvegardes de fichiers de Camoo, ou par une copie FTP du dossier.
- **Restauration** :
  1. sur une base vide, appliquer les migrations (`php bin/migrate.php`, ou un déploiement) ;
  2. lancer `php bin/backup.php restore storage/sauvegardes/<fichier>` (en local, ou sur un serveur avec accès en ligne de commande).

  La restauration refuse un fichier pris à un autre niveau de migrations.
- **Testé** : `tests/Unit/BackupTest.php` sauvegarde une base, la restaure dans une base vide et compare les tables, accents compris. Elle vérifie aussi la rotation et le refus d'un niveau de migrations différent. **À refaire une fois sur MySQL** : récupérer un fichier de production par FTP et le restaurer dans une base MySQL locale.

## 4. Tenue en charge (T056, SC-005)

Script : `php tests/load/charge.php <adresse> <lectures simultanées> [tours]`.
- Chaque lecteur ouvre une page (accueil, rubrique ou article), puis envoie la balise de mesure, comme `site.js`.
- Succès : aucune erreur, 95 % des pages en moins de 2 s.

Mesures du 2026-12-25 depuis le poste de développement (réseau d'entreprise) :

| Lecteurs simultanés | Pages | Erreurs | Médiane | 95 % |
|---|---|---|---|---|
| 20 | 20 | 0 | 2,4 s | 7,1 s |
| 50 | 100 | 0 | 2,5 s | 9,0 s |

**Aucune erreur, mais ces temps mesurent surtout la connexion du poste.** Même la feuille de style, un simple fichier statique, met 0,5 s à arriver, dont 0,27 s rien que pour se connecter. Les pages de rubrique sont déjà servies depuis le cache, aussi vite qu'un fichier statique. Le test à 500 lecteurs reste à faire depuis une machine bien connectée (par exemple un petit serveur loué pour une heure), après avoir prévenu Camoo pour ne pas déclencher sa protection anti-attaque.

## 5. Après l'activation du HTTPS

Ajouter dans `public/.htaccess`, puis déployer :

```apache
RewriteCond %{HTTPS} !=on
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
Header always set Strict-Transport-Security "max-age=31536000"
```

Puis passer `APP_URL=https://ladepeche.trugroup.cm` dans le `.env` du serveur.
