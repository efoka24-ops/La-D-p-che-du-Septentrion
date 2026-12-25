# Plan d'implémentation : La Dépêche du Septentrion

**Branche** : `001-journal-plateforme` | **Date** : 2026-12-18, révisé le 2026-12-24 | **Spec** : [spec.md](spec.md)

## Résumé
Une application PHP sur Camoo sert le site public (HTML mis en cache) et le back-office de rédaction, conformes au prototype « La Dépêche du Septentrion ». Paiements Orange Money et MTN MoMo par apisungku (virement sur facture enregistré à la main pour l'Entreprise), codes et reçus SMS par teeeotp, édition PDF du jour produite par cron.

## Contexte technique
- **Langages** : PHP 8.1, JavaScript sans framework pour le back-office, SQL
- **Dépendances** : Slim 4, Twig, symfony/translation, HTML Purifier, PHPMailer, Editor.js, mPDF, PHPUnit, Playwright
- **Stockage** : MySQL 8 (utf8mb4) ; originaux des images hors racine web ; aucun fichier vidéo ou audio
- **Tests** : PHPUnit (règles), Playwright (parcours), Lighthouse en CI (3G simulée)
- **Plateforme** : mutualisé Camoo, HTTPS ; navigateurs mobiles
- **Performance** : article en moins de 3 s en 3G, 500 lectures simultanées, brève visible en moins de 1 min
- **Langues** : français et anglais ; traductions de l'interface publique dans `translations/fr.yaml` et `translations/en.yaml` (symfony/translation, sans dépendance réseau) ; back-office en français
- **Échelle** : à confirmer (Q3) ; hypothèse 20 articles et 30 brèves par jour (chacun en deux langues), reprise de plusieurs milliers d'articles, 39 comptes de rédaction (maquette des utilisateurs)

## Vérification de la constitution
| Principe | Réponse du plan | État |
|---|---|---|
| I. Rédaction décide | Machine d'états testée ; publication des articles réservée au rédacteur en chef ; directeur de la publication sans écriture ni publication ; reprise mise en ligne par lot seulement pour des articles vérifiés un par un ; administrateur et commercial sans accès éditorial ni vue sur les contenus non publiés ; rôles de la rédaction attribués par le rédacteur en chef ou le directeur de la publication, rédacteur en chef nommé par le directeur de la publication seul ; aucune publication en lot hors la mise en ligne d'un lot de reprise d'articles vérifiés un par un | Conforme |
| II. Transparence | Corrections et dépublications sont des entrées datées ; corbeille réservée aux brouillons | Conforme |
| III. Sources | Notes internes dans une table à part, jamais rendues côté public ; pas de compteur de lecture par visiteur, donc pas de suivi ; double confirmation des lettres | Conforme |
| IV. 3G | HTML en cache, images WebP, publicité chargée après le texte, pas d'interstitiel | Conforme ; mesure en CI |
| V. Partage | Adresses stables, redirections (y compris rubriques déplacées), données structurées | Conforme |
| VI. Sécurité | Code SMS à chaque connexion pour administrateur, directeur de la publication, rédacteur en chef, secrétariat de rédaction et commercial, codes de secours ; pas de lien de connexion pour eux ; audit sans corps de texte, partie éditoriale réservée au rédacteur en chef et au directeur de la publication ; secrets dans `.env` | Conforme |
| VII. Tests d'abord | Tâches [TDD] | Conforme |
| VIII. Simplicité | apisungku, teeeotp réutilisés ; vidéo et son par lien plutôt qu'hébergés ; carte bancaire reportée | Conforme |

## Structure
```text
journal-en-ligne/
├── app/
│   ├── Public/        # accueil, rubrique, article, dossier, fil info, recherche, RSS, plan de site, édition du jour
│   ├── Newsroom/      # articles, brèves, circuit, une, rubriques, dossiers, médias, corrections
│   ├── Readers/       # comptes lecteurs, commentaires, lettres, abonnements, comptes rattachés
│   ├── Ads/           # emplacements et campagnes
│   ├── Common/        # auth, code SMS, rôles et rubriques autorisées, audit, cache, cron, nettoyage
│   └── Integrations/  # apisungku, teeeotp, envoi d'e-mails en masse, PDF
├── templates/         # Twig public et back-office, d'après le prototype
├── public/            # index.php, assets, cache HTML, tailles d'images
├── database/migrations/
├── tests/             # Unit, Http, e2e
└── infra/             # déploiement FTP, .htaccess, cron
```

## Points de conception
1. **Cache** : publier, corriger ou dépublier un article ou une brève régénère les pages touchées (article, rubriques, accueil, auteur, dossier, fil). Apache sert le fichier sans lancer PHP.
2. **Articles payants** : la page en cache ne contient que le chapeau et les premières lignes ; la suite est fournie par PHP après contrôle de l'abonnement. Pas de compteur d'articles gratuits, donc rien à mémoriser par visiteur.
3. **Sans publicité** : les emplacements sont insérés par un petit script après le texte ; il ne les demande pas si la session est celle d'un abonné Intégral ou Entreprise.
4. **Paiement** : l'abonnement est créé « en attente » avant l'appel à apisungku. Il n'est activé qu'après vérification du statut auprès de la passerelle, jamais sur la seule foi d'une notification.
5. **Renouvellement** : le Mobile Money n'a pas de prélèvement automatique. Un cron crée à J-3 une `renewal_requests` et envoie la demande de paiement par apisungku ; rappel SMS à J0 ; au-delà de 3 jours de grâce, l'abonnement passe « échu ». Un paiement reçu pendant la grâce fait partir la nouvelle période de l'échéance ; après la grâce, du jour du paiement. Pour l'Entreprise, pas de demande Mobile Money : le commercial est prévenu à J-30 pour la facture. L'essai de 7 jours se termine sans paiement.
6. **Archives** : la suite d'un article payant de plus de 12 mois n'est servie qu'aux formules qui donnent accès aux archives.
7. **Notes internes** : modèle séparé ; un test vérifie qu'aucun gabarit public n'y accède.
8. **Code SMS** : code à 6 chiffres, valable 5 min, 3 essais, envoyé par teeeotp, pour administrateur, directeur de la publication, rédacteur en chef, secrétariat de rédaction et commercial ; sans réseau SMS, un des 10 codes de secours remis à l'activation du compte.
9. **Audit** : chaque entrée porte un domaine ; l'écran filtre selon le rôle (l'administrateur ne voit pas le domaine éditorial ; le rédacteur en chef le voit ; le directeur de la publication voit tout) ; seuls les noms des champs modifiés sont gardés, le contenu reste dans `article_versions`.
10. **Droits par rubrique** : contrôle côté serveur à chaque route du back-office, pas seulement dans les listes.
11. **Édition du jour** : cron à 6 h ; mPDF assemble la une, les articles publiés la veille par rubrique, puis l'éditorial et les brèves ; 40 pages au plus ; fichier servi par PHP après contrôle de la formule.
12. **Mesure et plus lus** : une balise sans cookie (`navigator.sendBeacon`) envoie « lecture » à l'ouverture et « lecture complète » en fin d'article. Le point d'arrivée est un script PHP minimal qui ajoute une ligne à un fichier horaire, sans base de données ni session ; si Camoo donne accès au journal d'accès d'Apache, la balise vise plutôt une image statique de 1 px et aucun PHP ne s'exécute. Toutes les 5 min, un cron importe les lignes dans `page_views_hourly` ; toutes les 15 min, il calcule les plus lus sur 24 h et régénère le bloc de l'accueil ; chaque nuit, il agrège dans `page_views_daily`. Le test de charge inclut la balise. La mesure fait partie du MVP ; seul le tableau de bord est en V3.
13. **Saisie des lecteurs** : commentaires, droits de réponse et champs d'inscription sont stockés en texte brut et échappés à l'affichage par Twig ; aucune balise n'est acceptée, les liens restent du texte. Limites : 2 000 caractères (commentaire), 5 000 (droit de réponse).
14. **Attribution des rôles** : un service unique `RoleAssignment` porte les règles (rédaction attribuée par le rédacteur en chef ou le directeur de la publication, rédacteur en chef nommé ou retiré par le directeur de la publication seul, Administrateur et Commercial par l'administrateur, pas de cumul, dernier rédacteur en chef protégé) ; il écrit l'audit et envoie l'e-mail au rédacteur en chef et au directeur de la publication. Aucun écran ne contourne ce service. Les premiers comptes (directeur de la publication, rédacteur en chef) sont créés par un script d'installation à usage unique (`/installation/{jeton}`), supprimé ensuite ; `bin/console` sert seulement si Camoo donne un accès en ligne de commande.
15. **Page d'arrivée par rôle** : `GET /redaction` redirige selon le rôle (tableau de bord éditorial, « Abonnements & publicité », « Utilisateurs & rôles »). Les gabarits du back-office reçoivent un contexte filtré : les compteurs et listes éditoriaux ne sont jamais calculés pour l'administrateur ni le commercial.
16. **Virement Entreprise** : le commercial saisit référence bancaire, montant, période et nombre de comptes, et joint le justificatif (PDF ou image, 5 Mo au plus, stocké hors racine web, servi par PHP après contrôle du rôle). L'enregistrement crée le `payments` et active l'abonnement dans une même transaction. Pas de modification : annulation motivée.
17. **Jalons** : un réglage par jalon (`features.v2`, `features.v3`) masque routes, liens et blocs non livrés (abonnement, commentaires, lettres, alertes, direct). Une route masquée répond 404.
18. **Deux langues** : un article a une ligne commune et une `article_translations` par langue ; la validation exige les deux traductions relues (sauf article repris). Le cache HTML est écrit par langue (`cache/fr/...`, `cache/en/...`) ; publier ou corriger régénère les deux. Bascule de langue par lien vers la page équivalente, la langue est donnée par l'adresse seule, sans cookie (la mesure d'audience reste sans cookie) ; les liens d'une page restent dans sa langue. Recherche FULLTEXT par langue (index sur `article_translations`). Les champs textuels des images, mots-clés, auteurs, dossiers, corrections et entrées de direct existent dans les deux langues. La marque « relue » d'une langue est posée par le secrétariat ou le rédacteur en chef, jamais par son rédacteur, et s'efface à toute modification. Deux PDF du jour, produits l'un après l'autre (6 h et 6 h 05) pour ménager la mémoire de mPDF.
19. **Prix** : `plan_prices` garde chaque proposition ; le prix en vigueur est le dernier validé dont la date d'effet est passée. La validation par le directeur de la publication écrit l'audit, fixe `prix garanti jusqu'au` pour les abonnés en cours et programme le préavis par e-mail et SMS (30 jours).
20. **Reprise** : le rédacteur en chef lance l'import depuis l'écran Reprise ; un job de la file (cron chaque minute, ou `bin/console reprise:importer` si SSH existe) lit la source par paquets de 200 articles, passe chaque contenu dans le même nettoyage HTML Purifier que l'éditeur, reprend où il s'est arrêté, télécharge les images, crée articles (statut « à vérifier »), `import_items` et redirections. Rien n'est visible avant la mise en ligne. Les articles repris gardent leur date d'origine et n'entrent ni dans les nouveautés, ni dans les plus lus, ni dans le plan de site d'actualité (seulement dans le plan de site général). Les images sans crédit reçoivent le crédit par défaut du lot s'il est fixé ; le texte alternatif reprend la légende d'origine. La page anglaise d'un article non traduit est en noindex et absente du hreflang. Le format de la source décide du lecteur d'import (base ou export de l'ancien site, ou PDF) : à fixer à l'inventaire.
21. **Directeur de la publication** : rôle de la rédaction à part ; lecture de tout le back-office, dépublication motivée, validation des prix, suivi de la reprise, attribution des rôles de la rédaction. Créé par le script d'installation ; changé ensuite par un nouveau jeton d'installation remis par TRU GROUP ; un seul compte actif.
