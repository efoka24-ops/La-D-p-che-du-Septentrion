# Recette du back-office — liste de vérifications

**Site :** http://ladepeche.trugroup.cm · **Back-office :** http://ladepeche.trugroup.cm/redaction/connexion

Cochez chaque ligne quand le résultat attendu est bien obtenu. Si quelque chose ne va pas, notez le numéro de la ligne, ce que vous avez fait et ce qui s'est affiché (une capture d'écran aide beaucoup).

**Avant de commencer**
- Utilisez les articles « [Démo] » pour vos essais : ils seront tous retirés avant l'ouverture.
- Tant que la clé SMS (teeeotp) n'est pas en place, le directeur de la publication, le rédacteur en chef, le secrétariat, l'administrateur et le commercial se connectent avec un **code de secours**, et chaque connexion en consomme un.
- Tant que le **cron** n'est pas programmé chez Camoo, trois choses ne marchent pas encore : la **publication programmée**, le classement **« Les plus lus »** et la **sauvegarde de nuit**. Les lignes concernées sont marquées ⏳.
- Comptes à prévoir :
  - **DP** : directeur de la publication, déjà créé ;
  - **RC** : rédacteur en chef, invité à l'installation ;
  - **J** : un journaliste de test, invité par le RC ;
  - **SR** : un secrétaire de rédaction de test, invité par le RC ;
  - **ADM** : l'administrateur, s'il a été invité.

---

## A. Connexion et comptes

| # | Qui | Faire | Résultat attendu | OK |
|---|---|---|---|---|
| A1 | DP | Se connecter avec e-mail, mot de passe et un code de secours | Arrivée sur le tableau de bord éditorial | ☐ |
| A2 | DP | Se connecter avec un mot de passe faux | « E-mail ou mot de passe incorrect », sans dire si l'adresse existe | ☐ |
| A3 | DP | Réutiliser un code de secours déjà utilisé | Code refusé | ☐ |
| A4 | RC | Ouvrir l'e-mail d'invitation et choisir un mot de passe (12 caractères au moins) | Compte activé, 10 codes de secours affichés une seule fois | ☐ |
| A5 | RC | Menu « Utilisateurs & rôles » → inviter **J** (journaliste) en lui attribuant des rubriques | Invitation envoyée ; J la reçoit par e-mail | ☐ |
| A6 | RC | Inviter **SR** (secrétaire de rédaction) | Invitation envoyée | ☐ |
| A7 | J | Accepter l'invitation et se connecter | Connexion **sans** code SMS ; seules ses rubriques sont proposées | ☐ |
| A8 | DP | Essayer d'inviter un administrateur | Refusé : seul un administrateur peut nommer un administrateur | ☐ |
| A9 | ADM | Accepter l'invitation et se connecter | Arrivée sur « Utilisateurs & rôles » ; **aucun** menu Articles | ☐ |
| A10 | ADM | Essayer d'ouvrir `/redaction/articles` en tapant l'adresse | Accès refusé | ☐ |
| A11 | Tous | Rester 4 h sans rien faire, puis cliquer | Retour à la page de connexion | ☐ |
| A12 | RC | Suspendre puis réactiver le compte J | J ne peut plus se connecter, puis le peut de nouveau | ☐ |

## B. Écrire un article (journaliste)

| # | Qui | Faire | Résultat attendu | OK |
|---|---|---|---|---|
| B1 | J | Articles → Nouvel article → choisir une rubrique | L'éditeur s'ouvre, avec les onglets Français et Anglais | ☐ |
| B2 | J | Remplir surtitre, titre, chapeau et 3 paragraphes en français, attendre quelques secondes | « Enregistré » s'affiche tout seul | ☐ |
| B3 | J | Ajouter un intertitre, une citation et un lien YouTube | Les blocs s'affichent dans l'éditeur | ☐ |
| B4 | J | Remplir l'onglet Anglais | Le texte anglais est enregistré à part | ☐ |
| B5 | J | Médiathèque → importer une photo JPG (moins de 10 Mo), remplir légende, texte alternatif et crédit | L'image apparaît dans la médiathèque | ☐ |
| B6 | J | Importer un fichier vidéo .mp4 | Refusé, avec le conseil de mettre un lien YouTube ou Facebook | ☐ |
| B7 | J | Choisir l'image comme image principale de l'article | L'image apparaît en tête de l'article | ☐ |
| B8 | J | Bouton « Aperçu » (FR, puis EN) | L'article s'affiche comme sur le site, **non visible** du public | ☐ |
| B9 | J | Copier l'adresse de l'article et l'ouvrir dans une fenêtre privée | Page introuvable : un brouillon n'est jamais public | ☐ |
| B10 | J | « Proposer » | Statut « Proposé » | ☐ |
| B11 | J | Essayer de publier | Pas de bouton Publier pour un journaliste | ☐ |

## C. Relire et publier (secrétariat, rédacteur en chef)

| # | Qui | Faire | Résultat attendu | OK |
|---|---|---|---|---|
| C1 | J + SR | J garde l'article ouvert ; SR l'ouvre en même temps | SR voit « réservé par J », en lecture seule | ☐ |
| C2 | SR | Après la fermeture par J, ouvrir l'article et « Commencer la relecture » | Statut « En relecture » | ☐ |
| C3 | SR | Corriger une faute, puis marquer **Français relu** et **Anglais relu** | Les deux marques « relue » sont posées | ☐ |
| C4 | SR | Modifier une phrase en anglais après l'avoir marqué relu | La marque « Anglais relu » disparaît, il faut relire | ☐ |
| C5 | RC | Essayer de valider avec une seule langue relue | Refusé, avec un message clair | ☐ |
| C6 | RC | Les deux langues relues → « Valider et publier » | L'article est en ligne, en français et en anglais | ☐ |
| C7 | Public | Ouvrir l'accueil et la rubrique | L'article apparaît ; la version anglaise est sous `/en/` | ☐ |
| C8 | RC | Historique → ouvrir une ancienne version → la restaurer | Le texte d'avant revient | ☐ |
| C9 | SR | Ajouter une note interne sur un article, puis la marquer résolue | La note s'affiche, puis passe en résolue ; jamais visible du public | ☐ |
| C10 | SR/RC | Menu « À valider (téléphone) », depuis un téléphone | Liste lisible, relecture possible sur petit écran | ☐ |
| C11 | ⏳ RC | Programmer un article à +5 min | Il se publie tout seul à l'heure dite (une fois le cron en place) | ☐ |

## D. Corriger et retirer

| # | Qui | Faire | Résultat attendu | OK |
|---|---|---|---|---|
| D1 | RC | Corriger une coquille sur un article publié et republier | Le site montre le texte corrigé | ☐ |
| D2 | SR/RC | Ajouter une **correction visible** (erreur sur un fait) | La correction s'affiche, datée, en fin d'article | ☐ |
| D3 | RC | Dépublier un article « [Démo] » sans motif | Refusé : le motif est obligatoire | ☐ |
| D4 | RC | Dépublier avec un motif et un avis aux lecteurs | L'article disparaît des listes ; son ancienne adresse montre l'avis | ☐ |
| D5 | DP | Dépublier un article | Possible : c'est le seul geste éditorial du DP | ☐ |
| D6 | DP | Essayer de modifier le texte d'un article | Impossible : le DP lit tout mais ne rédige pas | ☐ |
| D7 | J | Mettre un de ses brouillons à la corbeille | Il disparaît de la liste (supprimé pour de bon après 30 jours, avec le cron) | ☐ |

## E. Fil info, une, rubriques

| # | Qui | Faire | Résultat attendu | OK |
|---|---|---|---|---|
| E1 | J | Fil info → écrire une brève en français **seulement** | Refusée : il faut aussi le texte anglais | ☐ |
| E2 | SR | Brève en français et en anglais, avec sa source → Publier | Elle apparaît en tête du « Fil info » de l'accueil | ☐ |
| E3 | SR | Retirer la brève | Elle disparaît du site | ☐ |
| E4 | RC | La une → choisir 5 articles, changer leur ordre, enregistrer | L'accueil reprend cet ordre ; le premier est la grande une | ☐ |
| E5 | J/SR | Ouvrir « La une » | Menu absent : seul le RC compose la une | ☐ |
| E6 | RC | Rubriques → renommer une sous-rubrique, puis rétablir le nom | Le menu du site suit ; l'ancienne adresse redirige vers la nouvelle | ☐ |
| E7 | RC | Changer l'ordre des rubriques | Le menu du site suit le nouvel ordre | ☐ |
| E8 | RC | Masquer une rubrique, puis la réafficher | Elle disparaît du menu, puis revient | ☐ |
| E9 | SR | Auteurs → créer une fiche auteur et l'associer à un article | La page auteur liste l'article | ☐ |
| E10 | SR | Dossiers → créer un dossier et y mettre 2 articles | La page du dossier les affiche | ☐ |
| E11 | ⏳ Public | « Les plus lus » sur l'accueil | Mis à jour tous les quarts d'heure, une fois le cron en place | ☐ |

## F. Publicité et abonnements (commercial, DP)

| # | Qui | Faire | Résultat attendu | OK |
|---|---|---|---|---|
| F1 | ADM | Inviter un compte **commercial** | Invitation envoyée (seul l'administrateur peut le faire) | ☐ |
| F2 | Commercial | Se connecter | Arrivée sur « Abonnements & publicité » ; aucun article non publié visible | ☐ |
| F3 | Commercial | Campagnes publicitaires → créer une campagne avec une image et des dates | La bannière s'affiche sur le site pendant ces dates | ☐ |
| F4 | Commercial | Proposer des prix d'abonnement | Prix en attente de validation | ☐ |
| F5 | DP | Valider les prix proposés | Prix validés (les abonnements restent fermés jusqu'à la V2) | ☐ |

## G. Journal d'audit et sécurité

| # | Qui | Faire | Résultat attendu | OK |
|---|---|---|---|---|
| G1 | DP | Journal d'audit | Toutes les actions : connexions, rôles, publications, dépublications | ☐ |
| G2 | ADM | Journal d'audit | Connexions et administration seulement, **pas** les actions éditoriales | ☐ |
| G3 | RC | Journal d'audit | Les actions éditoriales sont visibles, sans le texte des articles | ☐ |
| G4 | Tous | Se déconnecter, puis faire « Précédent » dans le navigateur et cliquer | Retour à la page de connexion | ☐ |

---

## Après la recette

1. Envoyez la liste des lignes qui ne vont pas (numéro, compte utilisé, ce qui s'est affiché).
2. Quand tout est coché : retrait du contenu « [Démo] », puis deux semaines d'usage réel par la rédaction (T072) avant la décision d'ouverture.
