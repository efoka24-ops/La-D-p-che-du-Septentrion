# Spécification : La Dépêche du Septentrion, site et back-office

**Branche** : `001-journal-plateforme` | **Créée le** : 2026-12-18 | **Révisée le** : 2026-12-24 (cinq passes d'analyse, avec les décisions sur langues, reprise, prix et directeur de la publication) | **Statut** : brouillon
**Source** : demande « un journal en ligne avec le back-office », puis prototype « La Dépêche du Septentrion » (18 écrans) et analyse `/speckit-analyze` du 2026-12-24.

## Contexte
- **Titre** : La Dépêche du Septentrion, quotidien d'information générale en ligne.
- **Éditeur** : TRU GROUP SARL, Maroua (Extrême-Nord, Cameroun). Le directeur de la publication est désigné par TRU GROUP.
- **Territoire** : le Grand Nord (Adamaoua, Nord, Extrême-Nord), avec l'actualité nationale et internationale.
- **Lectorat** : surtout sur téléphone, souvent en 3G.
- **Langues** : français et anglais. Tout contenu éditorial nouveau (articles, brèves, une, rubriques, mots-clés, dossiers, pages d'auteur, légendes et textes alternatifs des images, mentions de correction, pages fixes, lettres, alertes, entrées de direct) paraît dans les deux langues.
- **Modèle économique** : mixte, gratuit avec publicité plus abonnements (formules Essentiel, Intégral, Entreprise).
- **Identité** : logo « DS » (proposition C du prototype).
- **Prototype de référence** : canvas « La Dépêche du Septentrion — Journal en ligne & back-office » (accueil, article, rubrique, abonnement, versions mobiles, 11 écrans de back-office dont la connexion, le fil info et la reprise, planche des logos : 18 écrans).

## Acteurs
| Acteur | Rôle |
|---|---|
| Lecteur | Lit, cherche, partage, commente, s'inscrit aux lettres |
| Abonné | Lecteur payant : articles payants, et selon la formule, PDF du jour, archives, navigation sans publicité |
| Journaliste | Rédige et propose dans ses rubriques autorisées ; ne publie pas |
| Contributeur | Propose des tribunes (rubrique Opinions) ; ne publie pas |
| Secrétaire de rédaction | Relit, corrige, valide la relecture ; publie les brèves du fil info |
| Directeur de la publication | Responsable légal du journal, désigné par TRU GROUP : voit tout le back-office (y compris brouillons, journal d'audit complet et données commerciales), valide les prix, suit la reprise des contenus, attribue les rôles de la rédaction, peut dépublier un article avec motif ; n'écrit ni ne publie |
| Rédacteur en chef | Seul à publier et programmer les articles ; dépublie (le directeur de la publication le peut aussi) ; compose la une ; arbitre les corrections ; attribue les rôles de la rédaction (sauf celui de rédacteur en chef) et les rubriques |
| Modérateur | Modère les commentaires |
| Commercial | Publicité, abonnements, enregistrement des virements Entreprise ; aucun accès éditorial |
| Administrateur | Comptes, rôles Administrateur et Commercial, réglages, sécurité ; aucun droit éditorial, ne peut attribuer aucun rôle de la rédaction |

Les rôles de la rédaction sont : directeur de la publication, rédacteur en chef, secrétaire de rédaction, journaliste, contributeur, modérateur. Un compte de la rédaction ne peut pas être aussi administrateur ou commercial. Il y a un seul directeur de la publication à la fois ; son compte est créé ou changé uniquement par un script d'installation à usage unique, sur désignation de TRU GROUP. La gestion des photos n'est pas un rôle à part : c'est une permission « médiathèque » donnée aux journalistes. Le responsable de rubrique est un attribut de la rubrique.

## Jalons
| Jalon | Stories |
|---|---|
| **MVP** | US1 à US8, US13, US16, US17, US18 |
| **V2** | US9 à US12 |
| **V3** | US14, US15 |

La publicité (US13) fait partie du MVP : c'est la seule recette avant l'abonnement. Tant qu'un jalon n'est pas livré, ce qui en dépend est masqué sur le site et dans le back-office : pas de bouton « S'abonner », de commentaires, d'inscription aux lettres ni d'alerte avant la V2, pas de direct avant la V3.

## Vocabulaire
| Terme | Sens | Visible du public |
|---|---|---|
| Prioritaire | Article à relire en premier ; il passe en tête de la file de relecture | Non |
| Alerte | Notification web envoyée aux lecteurs inscrits aux alertes (case « Envoyer une notification ») | Oui |
| Bandeau direct | Bandeau « En direct » affiché sur toutes les pages pendant un direct (US14) | Oui |

Le mot « urgent » n'est pas utilisé dans l'outil.

## User stories

### US1 : Lire l'actualité (P1)
Accueil avec la une, le fil info, les plus lus, les blocs de rubriques et la rubrique Opinions (éditorial, tribune, chronique). Pages de rubrique et page article (surtitre, titre, chapeau, auteur, dates, image et crédit, corps, encadrés, articles liés, temps de lecture).
**Test indépendant** : depuis un téléphone en 3G, ouvrir l'accueil puis un article.
1. **Given** un article publié, **When** un lecteur l'ouvre, **Then** il voit titre, chapeau, auteur, date de publication et de mise à jour, temps de lecture et crédit de l'image.
2. **Given** une connexion 3G, **When** l'article se charge, **Then** le texte est lisible en moins de 3 s.
3. **Given** un article non publié, programmé ou dépublié, **When** on ouvre son adresse, **Then** il n'est pas visible.
4. **Given** une rubrique, **When** on l'ouvre, **Then** ses articles sont listés du plus récent au plus ancien, page par page, filtrables par sous-rubrique.
5. **Given** l'accueil, **When** il s'affiche, **Then** il montre les 5 articles les plus lus des dernières 24 h, recalculés au moins toutes les 15 min.

### US2 : Rédiger un article (P1)
Éditeur en blocs (paragraphe, intertitre, citation, image, vidéo ou son par lien, carte par lien OpenStreetMap, encadré, article lié), brouillon automatique, aperçu, commentaires internes en marge.
**Test indépendant** : écrire un article complet et le prévisualiser comme le lecteur.
1. **Given** un journaliste, **When** il écrit, **Then** le brouillon est sauvegardé toutes les 30 s sans perte en cas de coupure.
2. **Given** du texte collé depuis Word ou un site, **When** il est enregistré, **Then** tout code non autorisé est retiré.
3. **Given** deux personnes sur le même article, **When** la seconde l'ouvre, **Then** elle est prévenue qu'il est en cours d'édition.
4. **Given** un article, **When** on consulte son historique, **Then** chaque version est datée, attribuée et restaurable.
5. **Given** un titre ou une description, **When** on les saisit, **Then** le nombre de caractères est affiché avec la limite conseillée (titre 90, description 160).

### US3 : Circuit de validation et publication (P1)
États : brouillon, proposé, en relecture, validé, programmé, publié, dépublié. Voir `contracts/workflow.md`.
**Test indépendant** : faire passer un article de la proposition à la publication avec trois comptes.
1. **Given** un journaliste ou un contributeur, **When** il tente de publier, **Then** l'action est refusée ; il ne peut que proposer.
2. **Given** un secrétaire de rédaction, **When** il tente de publier un article, **Then** l'action est refusée ; il ne peut que valider la relecture.
3. **Given** un article validé, **When** le rédacteur en chef le programme, **Then** il paraît à l'heure prévue, à 1 minute près.
4. **Given** un article renvoyé, **When** il revient à l'auteur, **Then** le motif est visible.
5. **Given** une dépublication, **When** elle est demandée, **Then** un motif est exigé et l'adresse affiche un avis au lieu d'une erreur.
6. **Given** une sélection de plusieurs articles, **When** on applique une action en lot, **Then** seuls « programmer » (articles validés), « changer de rubrique » et « mettre à la corbeille » (brouillons) sont possibles ; aucune publication ni suppression d'un article publié en lot. Seule exception : la mise en ligne d'un lot de reprise, qui ne contient que des articles vérifiés un par un (US18).
7. **Given** un article publié, **When** quelqu'un tente de le supprimer, **Then** l'action est refusée ; seule la dépublication motivée est possible.
8. **Given** le rédacteur en chef sur un article en relecture, **When** il choisit « Valider et publier » (sur ordinateur ou téléphone), **Then** l'article est validé puis publié, et le journal du circuit garde deux entrées distinctes.
9. **Given** un article marqué « prioritaire », **When** il est proposé, **Then** il passe en tête de la file de relecture ; ce marquage ne change rien sur le site.

### US4 : Rubriques, mots-clés, auteurs, dossiers et une (P1)
Rubriques de premier niveau au lancement, dans l'ordre du menu : Politique, Économie, Société, Régions, International, Sport, Culture, Tech, Opinions. Sous-rubriques prévues : Économie › Agriculture, Entreprises, Finances publiques, Emploi, Innovation ; Régions › Grand Nord.
**Test indépendant** : créer une sous-rubrique, composer la une et vérifier l'accueil et le menu.
1. **Given** le rédacteur en chef, **When** il réordonne la une, **Then** l'accueil change sans republier les articles.
2. **Given** une rubrique, **When** on lui ajoute une sous-rubrique, **Then** elle apparaît sous sa parente (2 niveaux au plus) avec une adresse `/parente/enfant`.
3. **Given** le menu des rubriques, **When** on le réordonne ou masque une rubrique, **Then** le menu du site suit.
4. **Given** un dossier, **When** on y rattache des articles, **Then** il a sa page et apparaît dans sa rubrique.
5. **Given** un auteur, **When** on ouvre sa page, **Then** on voit sa présentation et ses articles.
6. **Given** un mot-clé renommé ou fusionné, **When** son ancienne adresse est ouverte, **Then** elle redirige.

### US5 : Médiathèque, crédits et droits (P1)
**Test indépendant** : importer une photo et la retrouver en plusieurs tailles légères.
1. **Given** une image importée (JPG, PNG, WebP, 10 Mo au plus), **When** elle est enregistrée, **Then** des tailles adaptées aux écrans sont créées.
2. **Given** une image sans crédit, légende ou texte alternatif, **When** on l'insère dans un article à publier, **Then** la validation est bloquée.
3. **Given** une image aux droits limités (agence, usage unique), **When** la date de fin passe ou l'usage est atteint, **Then** elle est signalée.
4. **Given** une photo de téléphone, **When** elle est importée, **Then** ses métadonnées de localisation sont retirées.
5. **Given** une vidéo ou un son, **When** on veut l'ajouter, **Then** on colle un lien YouTube, Facebook ou SoundCloud ; aucun fichier vidéo ou audio n'est hébergé.
6. **Given** un média utilisé dans un article, **When** on tente de le supprimer, **Then** l'action est refusée.

### US6 : Comptes, rôles et sécurité du back-office (P1)
**Test indépendant** : avec un compte par rôle, vérifier qu'aucun ne dépasse ses droits.
1. **Given** un administrateur, le directeur de la publication, un rédacteur en chef, un secrétaire de rédaction ou un commercial, **When** il se connecte, **Then** un code à usage unique reçu par SMS (teeeotp) est exigé à chaque connexion.
2. **Given** un de ces comptes sans réseau SMS, **When** il saisit un des 10 codes de secours remis à l'activation, **Then** la connexion aboutit et ce code ne resservira plus.
3. **Given** ces mêmes rôles, **When** ils se connectent, **Then** aucun lien de connexion sans mot de passe n'est proposé.
4. **Given** 5 échecs de connexion, **When** une 6e tentative a lieu, **Then** le compte est verrouillé 15 min.
5. **Given** un commercial ou un administrateur, **When** il tente d'ouvrir ou modifier un article, **Then** l'accès est refusé.
6. **Given** un journaliste limité à certaines rubriques, **When** il crée ou ouvre un article d'une autre rubrique, **Then** l'accès est refusé.
7. **Given** une invitation, **When** 72 h passent sans activation, **Then** le lien expire.
8. **Given** une action éditoriale ou d'administration, **When** elle a lieu, **Then** elle figure au journal d'audit avec les noms des champs modifiés, jamais le corps du texte.
9. **Given** le journal d'audit, **When** l'administrateur le consulte, **Then** il voit les actions d'administration et de connexion ; les actions éditoriales ne sont visibles que du rédacteur en chef et du directeur de la publication, qui voit tout le journal.
10. **Given** un rédacteur en chef ou le directeur de la publication, **When** il invite un membre de la rédaction ou change son rôle ou ses rubriques, **Then** le changement s'applique et figure au journal d'audit ; nommer ou retirer un rédacteur en chef est réservé au directeur de la publication.
11. **Given** un administrateur, **When** il tente d'attribuer un rôle de la rédaction, à lui-même ou à un autre compte, **Then** l'action est refusée ; il ne peut créer, suspendre ou réactiver des comptes et attribuer que les rôles Administrateur et Commercial.
12. **Given** un compte de la rédaction, **When** on tente de lui ajouter le rôle Administrateur ou Commercial (ou l'inverse), **Then** l'action est refusée.
13. **Given** un changement de rôle, une suspension ou une réactivation d'un compte de la rédaction, **When** il a lieu, quel qu'en soit l'auteur, **Then** le rédacteur en chef et le directeur de la publication sont prévenus par e-mail. Seul le directeur de la publication peut retirer le rôle d'un rédacteur en chef.
14. **Given** une connexion réussie, **When** le back-office s'ouvre, **Then** la page d'arrivée dépend du rôle : tableau de bord éditorial pour la rédaction (avec, pour le directeur de la publication, les prix à valider et l'avancement de la reprise), page « Abonnements & publicité » pour le commercial, page « Utilisateurs & rôles » pour l'administrateur ; le commercial et l'administrateur ne voient jamais un titre, un compteur ou un extrait d'article non publié (constitution III).

### US7 : Recherche et historique (P1)
Recherche dans tous les articles publiés, quelle que soit leur date. À ne pas confondre avec les « archives » de l'abonnement (US12), qui désignent l'accès aux articles payants de plus de 12 mois.
1. **Given** un mot du titre ou du texte, **When** on cherche, **Then** les résultats publiés dans la langue de la page s'affichent, les plus pertinents d'abord, en moins de 1 s.
2. **Given** une période, **When** on filtre, **Then** seuls les articles de la période apparaissent.
3. **Given** un article payant dans les résultats, **When** un non-abonné le voit, **Then** son titre et son chapeau s'affichent avec la mention « payant ».

### US8 : Référencement et partage (P1)
1. **Given** un article publié, **When** il est partagé sur WhatsApp, Facebook ou X, **Then** titre, image et résumé s'affichent.
2. **Given** un nouvel article, **When** il paraît, **Then** il figure dans le plan de site d'actualité et le flux RSS.
3. **Given** un titre modifié après publication, **When** l'ancienne adresse est ouverte, **Then** elle redirige vers la nouvelle.

### US16 : Fil info (brèves) (P1)
Information courte, datée, publiée vite, affichée sur l'accueil et sur une page « Tout le fil ».
**Test indépendant** : publier une brève et la voir sur l'accueil.
1. **Given** un secrétaire de rédaction ou le rédacteur en chef, **When** il publie une brève (300 caractères au plus, source obligatoire), **Then** elle paraît sur l'accueil en moins de 1 min.
2. **Given** un journaliste, **When** il rédige une brève, **Then** il ne peut que la proposer ; un secrétaire de rédaction ou le rédacteur en chef la publie.
3. **Given** une brève publiée, **When** elle est corrigée ou retirée, **Then** la règle des corrections et des dépublications s'applique comme pour un article.
4. **Given** le fil info, **When** un non-abonné l'ouvre, **Then** il est toujours gratuit.
5. **Given** le back-office, **When** on ouvre la liste des articles, **Then** les brèves n'y figurent pas ; elles ont leur propre liste « Fil info » (écran BO-FilInfo du prototype).
6. **Given** un secrétaire de rédaction ou le rédacteur en chef sur son téléphone, **When** il ouvre le back-office, **Then** il peut publier une brève depuis le bloc « Brève express » (écran BO-Mobile), avec les mêmes règles que sur ordinateur.
7. **Given** une brève, **When** le rédacteur en chef coche « Envoyer une notification », **Then** une alerte part aux lecteurs inscrits, comme pour un article (à partir de la V2, avec US11 ; la case est masquée avant).
8. **Given** l'écran Fil info, **When** il s'affiche, **Then** il montre le délai moyen entre la publication et l'apparition sur l'accueil, pour suivre SC-009.

### US17 : Site en français et en anglais (P1)
Chaque article et chaque brève existe en français et en anglais. Le français est servi à la racine (`/politique/...`), l'anglais sous `/en/` (`/en/politics/...`). Le back-office reste en français.
**Test indépendant** : publier un article, l'ouvrir dans les deux langues et passer de l'une à l'autre.
1. **Given** un article, **When** on l'édite, **Then** l'éditeur montre deux onglets, Français et Anglais, avec titre, chapeau, corps, description et slug propres à chaque langue ; images, crédits, rubrique et mots-clés sont communs, mais la légende et le texte alternatif de chaque image existent dans les deux langues.
2. **Given** un article proposé avec la seule version française, **When** il arrive en relecture, **Then** la version anglaise peut être rédigée par un journaliste ou le secrétariat de rédaction pendant la relecture.
3. **Given** un article dont une langue manque ou n'est pas relue, **When** on tente de le valider, programmer ou publier, **Then** l'action est refusée ; les deux langues paraissent ensemble.
4. **Given** une brève, **When** on la publie, **Then** les textes français et anglais (300 caractères chacun) et la source sont exigés.
5. **Given** une page, **When** le lecteur choisit l'autre langue, **Then** il arrive sur la même page dans cette langue ; la langue est donnée par l'adresse, sans cookie, et les liens de la page restent dans cette langue.
6. **Given** une page publique, **When** un moteur de recherche l'indexe, **Then** elle déclare son équivalent dans l'autre langue (hreflang) ; plans de site et flux RSS existent par langue.
7. **Given** les rubriques, la une, les pages fixes, la page Abonnement, les lettres, les alertes, les reçus et les SMS aux lecteurs, **When** ils s'affichent ou partent, **Then** ils sont dans la langue du lecteur.
8. **Given** une correction de fond ou une dépublication, **When** elle est faite, **Then** elle s'applique aux deux langues, avec la mention dans chacune.
9. **Given** l'édition du jour, **When** elle est produite, **Then** deux PDF sont produits, un par langue.
10. **Given** une version d'article dans une langue, **When** un secrétaire de rédaction ou le rédacteur en chef l'a relue, **Then** il la marque « relue » ; toute modification ultérieure de cette langue retire la marque. L'auteur ne peut pas marquer sa propre version relue.
11. **Given** le tableau de bord éditorial, **When** il s'affiche, **Then** il montre le délai moyen entre la version française prête et la version anglaise relue, pour repérer les retards de traduction.

### US18 : Reprise des contenus existants (P1)
Le volume repris est important. Les contenus repris deviennent de vrais articles du site, vérifiés avant leur mise en ligne.
**Test indépendant** : importer un lot, le vérifier, le mettre en ligne, et suivre l'avancement.
1. **Given** un lot importé, **When** l'import se termine, **Then** chaque article est créé avec le statut « à vérifier », ses dates, son auteur, sa rubrique et ses images d'origine, sans être visible du public ; son contenu est nettoyé comme un texte collé (tout code non autorisé retiré).
2. **Given** un article à vérifier, **When** un secrétaire de rédaction ou le rédacteur en chef le contrôle (texte, dates, auteur, rubrique, images et crédits, payant ou non), **Then** il le marque « vérifié » ou le renvoie avec un motif ; chaque décision est tracée.
3. **Given** un lot dont des articles sont vérifiés, **When** le rédacteur en chef le met en ligne, **Then** seuls les articles vérifiés paraissent, à leur date d'origine, sans figurer dans les nouveautés, les plus lus ni le fil.
4. **Given** l'écran Reprise (BO-Reprise du prototype), **When** le directeur de la publication ou le rédacteur en chef l'ouvre, **Then** il voit par lot le nombre d'articles importés, à vérifier, vérifiés, renvoyés, en ligne et les erreurs d'import.
5. **Given** un article repris qui n'existe qu'en français, **When** il est mis en ligne, **Then** la page anglaise indique « Article disponible en français seulement », n'est pas indexée (noindex) et n'est pas déclarée en hreflang ; sa traduction est possible plus tard (exception à US17 pour la reprise seulement).
6. **Given** une ancienne adresse du site précédent, **When** on l'ouvre, **Then** elle redirige vers l'article repris.
7. **Given** un import relancé, **When** un article est déjà importé, **Then** il n'est pas dupliqué.
8. **Given** un lot, **When** le rédacteur en chef lui fixe un crédit par défaut (par exemple « Archives La Dépêche du Septentrion »), **Then** ce crédit s'applique aux images sans crédit du lot et le choix figure au journal d'audit ; le texte alternatif reprend la légende d'origine quand elle existe, sinon l'image est complétée ou retirée.
9. **Given** un article renvoyé, **When** il est corrigé par un secrétaire de rédaction ou un journaliste de sa rubrique, **Then** il revient « à vérifier ».
10. **Given** le rédacteur en chef sur l'écran Reprise, **When** il lance l'import d'un lot, **Then** l'import tourne en tâche de fond par paquets, sans qu'il faille un accès en ligne de commande au serveur.

### US9 : Corrections, errata et droit de réponse (P2)
1. **Given** une erreur de fond, **When** elle est corrigée, **Then** une mention datée apparaît sous l'article.
2. **Given** une demande de droit de réponse, **When** elle est reçue, **Then** elle est enregistrée avec un délai de traitement suivi.
3. **Given** le formulaire de droit de réponse, **When** le texte saisi contient du code, des balises ou des liens, **Then** il est enregistré en texte brut, liens neutralisés, 5 000 caractères au plus.

### US10 : Commentaires et modération (P2)
1. **Given** un lecteur connecté, **When** il commente, **Then** le commentaire attend la modération (ou paraît après, selon le réglage).
2. **Given** un commentaire signalé, **When** le seuil est atteint, **Then** il est masqué jusqu'à décision d'un modérateur.
3. **Given** un article sensible, **When** le rédacteur en chef le décide, **Then** les commentaires sont fermés.
4. **Given** un commentaire qui contient du code, des balises ou des liens, **When** il est enregistré, **Then** il est conservé en texte brut (aucune balise interprétée), les liens ne sont pas cliquables, et il fait 2 000 caractères au plus.

### US11 : Lettres d'information et alertes (P2)
1. **Given** un lecteur, abonné ou non, **When** il s'inscrit à la lettre du matin ou à une lettre de rubrique, **Then** il confirme par e-mail avant tout envoi. Les lettres sont gratuites et ne font partie d'aucune formule.
2. **Given** la lettre du matin, **When** 7 h (heure du Cameroun) arrive, **Then** elle part avec les articles choisis par la rédaction, dans la langue choisie par chaque inscrit.
3. **Given** un désabonnement, **When** il est demandé, **Then** il est immédiat.
4. **Given** un article ou une brève publié, **When** le rédacteur en chef coche « Envoyer une notification », **Then** une alerte part par notification web aux lecteurs inscrits aux alertes ; lui seul peut l'envoyer.

### US12 : Abonnement et articles payants (P2)
Paiement par Orange Money ou MTN Mobile Money, via la passerelle commune apisungku, pour l'Essentiel et l'Intégral. La formule Entreprise est payée par virement sur facture, enregistré par le commercial. La carte bancaire est hors périmètre.

| Formule | Contenu | Comptes |
|---|---|---|
| Essentiel | Articles payants publiés depuis moins de 12 mois | 1 |
| Intégral | Essentiel + archives (articles payants de plus de 12 mois) + PDF du jour + navigation sans publicité | 2 |
| Entreprise | Intégral, sur devis, facture unique payée par virement, interlocuteur dédié | fixé par contrat |

Les prix ne sont pas fixés dans la spec : ils se gèrent dans le back-office (écran Abonnements & publicité).

1. **Given** un article coché « payant » dans l'éditeur, **When** un non-abonné l'ouvre, **Then** il voit le chapeau, les premières lignes (nombre réglable) et l'offre ; les articles non cochés restent gratuits pour tous.
2. **Given** une formule, **When** le lecteur choisit la période, **Then** il peut payer au mois ou à l'année (l'année vaut 10 mois).
3. **Given** un nouveau lecteur au numéro vérifié, **When** il active l'essai de 7 jours (formule Intégral), **Then** il l'obtient une seule fois par numéro de téléphone ; à la fin de l'essai, l'accès se ferme sans aucun paiement automatique et une offre lui est proposée.
4. **Given** un paiement confirmé, **When** la passerelle le notifie, **Then** l'accès est ouvert sans reconnexion et un reçu part par e-mail et par SMS.
5. **Given** un paiement non confirmé, **When** le lecteur revient, **Then** l'accès reste fermé et le statut est vérifié auprès de la passerelle.
6. **Given** un abonné Intégral, **When** il ajoute un second compte, **Then** les deux accèdent aux contenus ; un troisième est refusé.
7. **Given** une échéance, **When** elle approche, **Then** une demande de paiement Mobile Money est envoyée à J-3 (à valider sur le téléphone de l'abonné, aucun prélèvement automatique), avec un rappel par SMS à J0.
8. **Given** une échéance non payée, **When** 3 jours de grâce sont passés, **Then** l'accès payant se ferme. Un paiement reçu pendant la grâce prolonge l'abonnement à compter de l'échéance ; un paiement reçu après la grâce ouvre une nouvelle période à compter du jour du paiement.
9. **Given** une résiliation, **When** elle est demandée, **Then** l'accès reste ouvert jusqu'à la fin de la période payée.
10. **Given** un abonné Intégral, **When** il ouvre la page de l'édition du jour, **Then** il télécharge le PDF du jour, produit automatiquement à 6 h : la une du jour, puis les articles (gratuits et payants) publiés la veille entre 0 h et 23 h 59, classés par rubrique, avec l'éditorial et les brèves de la veille en dernière page ; 40 pages au plus.
11. **Given** un abonné Essentiel ou un non-abonné, **When** il ouvre un article de plus de 12 mois marqué payant, **Then** il voit le chapeau et l'offre Intégral.
12. **Given** un moteur de recherche, **When** il indexe un article payant, **Then** il est signalé comme payant.
13. **Given** un contrat Entreprise, **When** le commercial enregistre le virement avec son justificatif (PDF ou image), la période et le nombre de comptes, **Then** l'abonnement s'ouvre pour cette période, un reçu part au client et l'opération figure au journal d'audit.
14. **Given** un abonnement Entreprise, **When** un compte de plus que le nombre prévu au contrat est rattaché, **Then** il est refusé.
15. **Given** un abonnement Entreprise, **When** son échéance est à 30 jours, **Then** le commercial est prévenu pour émettre la facture ; aucune demande Mobile Money n'est envoyée ; sans virement enregistré, les 3 jours de grâce s'appliquent comme pour les autres formules.
16. **Given** un virement enregistré, **When** on tente de le modifier ou de le supprimer, **Then** seule une annulation motivée est possible, elle aussi au journal d'audit.
17. **Given** un commercial, **When** il propose un nouveau prix pour une formule et une période, avec une date d'effet, **Then** le prix reste « en attente » et le directeur de la publication est prévenu ; rien ne change pour les lecteurs.
18. **Given** un prix en attente, **When** le directeur de la publication le valide ou le refuse (motif exigé pour un refus), **Then** la décision figure au journal d'audit ; un prix validé s'applique aux nouvelles souscriptions à sa date d'effet.
19. **Given** un abonné en cours, **When** un nouveau prix est validé, **Then** il garde son prix jusqu'à la première échéance située au moins 30 jours après la validation, et il est prévenu par e-mail et SMS au moins 30 jours avant.
20. **Given** un prix en vigueur, **When** on consulte une formule, **Then** l'historique des prix (qui a proposé, qui a validé, dates) est visible. Le prix de l'Entreprise reste fixé par contrat.
21. **Given** une baisse de prix validée, **When** elle prend effet, **Then** elle s'applique aussi aux abonnés en cours dès leur prochaine échéance, sans préavis. En l'absence du directeur de la publication, aucun prix ne change : il n'y a pas de suppléant.

### US13 : Publicité (P1, MVP)
Formats : bandeau haut 970 × 90, pavé article 300 × 250, grand angle rubrique 300 × 600, bannière bas d'écran mobile 320 × 50, encart de lettre 600 × 200. Pas d'interstitiel.
1. **Given** un emplacement, **When** une campagne est programmée, **Then** elle s'affiche aux dates prévues, chargée après le texte.
2. **Given** un abonné Intégral ou Entreprise, **When** il lit, **Then** aucune publicité ne s'affiche (dès la livraison d'US12 ; au MVP, tous les lecteurs voient la publicité).
3. **Given** un contenu sponsorisé, **When** il est publié, **Then** la mention « sponsorisé » est visible.
4. **Given** un commercial, **When** il consulte une campagne, **Then** il voit affichages et clics par jour.

### US14 : Direct et dernière minute (P3)
1. **Given** un direct ouvert, **When** un journaliste ajoute une entrée, **Then** elle apparaît chez les lecteurs en moins de 30 s.
2. **Given** un direct ouvert, **When** le rédacteur en chef active le bandeau direct, **Then** un bandeau « En direct » s'affiche sur toutes les pages jusqu'à ce qu'il le retire ou ferme le direct.

### US15 : Statistiques d'audience (P3)
1. **Given** la rédaction, **When** elle ouvre les statistiques, **Then** elle voit lectures, lectures complètes (fin d'article atteinte), sources, part mobile et conversion du paywall, par article, rubrique et jour, sans cookie ni donnée personnelle.

## Cas limites
- Article programmé modifié après validation : il repasse en relecture.
- Coupure pendant l'enregistrement ; deux onglets ouverts sur le même article.
- Article cité par d'autres sites puis dépublié.
- Paiement confirmé deux fois ou notifié en retard.
- Fuseau horaire : toutes les heures en heure du Cameroun.
- Pic d'audience sur un article viral.
- Journaliste retiré d'une rubrique alors qu'il y a des brouillons en cours : ils restent visibles du rédacteur en chef.
- Sous-rubrique déplacée : les anciennes adresses redirigent.
- Second compte Intégral partagé au-delà de la limite.
- Pas de PDF du jour si aucun article n'est publié (jour férié) : la page l'indique.
- Premiers comptes : le directeur de la publication et le premier rédacteur en chef sont créés à l'installation, sur désignation de TRU GROUP ; ensuite, seul le directeur de la publication nomme ou retire un rédacteur en chef. Le dernier rédacteur en chef actif ne peut pas perdre son rôle.
- Virement Entreprise reçu après la fin de la grâce : même règle que pour le Mobile Money, nouvelle période à compter de l'enregistrement.

## Exigences fonctionnelles
- **FR-001** : Le système DOIT publier articles, rubriques, pages d'auteur, dossiers et une.
- **FR-002** : Le système DOIT offrir un éditeur en blocs, avec brouillon automatique, aperçu, historique, commentaires internes et nettoyage du contenu.
- **FR-003** : Le système DOIT appliquer le circuit de validation, réserver la publication au rédacteur en chef et refuser toute publication ou suppression hors droits, y compris en lot ; seule exception, la mise en ligne d'un lot de reprise d'articles vérifiés un par un (FR-025).
- **FR-004** : Le système DOIT publier à l'heure programmée.
- **FR-005** : Le système DOIT gérer les images avec crédit, légende, texte alternatif, droits et tailles adaptées ; vidéos et sons par lien seulement.
- **FR-006** : Le système DOIT gérer rôles, code SMS à la connexion (avec codes de secours) pour le directeur de la publication, les rôles qui publient, l'administrateur et le commercial, et un journal d'audit sans corps de texte. Le rédacteur en chef et le directeur de la publication attribuent les rôles de la rédaction ; seul le directeur de la publication nomme ou retire un rédacteur en chef ; un rôle de la rédaction ne se cumule pas avec Administrateur ou Commercial ; le rédacteur en chef et le directeur de la publication sont prévenus de tout changement touchant la rédaction.
- **FR-007** : Le système DOIT offrir la recherche dans tous les articles publiés, dans la langue de la page, avec filtre par période.
- **FR-008** : Le système DOIT produire métadonnées de partage, données structurées, plan de site, RSS et redirections.
- **FR-009** : Le système DOIT afficher corrections et dépublications motivées, et suivre les droits de réponse.
- **FR-010** : Le système DOIT permettre commentaires, signalements et modération.
- **FR-011** : Le système DOIT gérer lettre du matin et lettres de rubrique avec double confirmation, désabonnement et alertes.
- **FR-012** : Le système DOIT gérer abonnements et articles payants avec paiement Orange Money et MTN Mobile Money, et virement sur facture enregistré avec justificatif pour la formule Entreprise.
- **FR-013** : Le système DOIT gérer emplacements et campagnes publicitaires, séparés de la rédaction, masqués pour les formules sans publicité.
- **FR-014** : Le système DOIT proposer le direct et son bandeau direct.
- **FR-015** : Le système DOIT mesurer l'audience sans cookie ni donnée personnelle.
- **FR-016** : Le site public DOIT exister en français et en anglais : chaque article et chaque brève paraît dans les deux langues, avec bascule de langue, adresses et métadonnées par langue (hors contenus repris non traduits).
- **FR-017** : Le système DOIT gérer un fil info de brèves publiables par le secrétariat de rédaction et le rédacteur en chef.
- **FR-018** : Le système DOIT gérer les formules Essentiel, Intégral et Entreprise, au mois ou à l'année, l'essai de 7 jours, les comptes rattachés (nombre fixé par contrat pour l'Entreprise), et le renouvellement par demande de paiement à chaque échéance avec 3 jours de grâce.
- **FR-019** : Le système DOIT produire chaque jour à 6 h l'édition PDF du jour, réservée aux formules qui l'incluent.
- **FR-020** : Le système DOIT limiter l'accès des journalistes et contributeurs à leurs rubriques autorisées.
- **FR-021** : Le système DOIT gérer des sous-rubriques sur 2 niveaux, un responsable par rubrique et l'ordre du menu.
- **FR-022** : Le système DOIT gérer des comptes lecteurs avec e-mail et numéro de téléphone vérifiés, un numéro par compte, et nettoyer tout texte saisi par un lecteur (nom, commentaire, droit de réponse).
- **FR-023** : Le back-office DOIT ouvrir sur une page d'arrivée propre à chaque rôle et ne jamais montrer de contenu non publié au commercial ni à l'administrateur.
- **FR-024** : Les prix des formules DOIVENT être proposés par le commercial dans le back-office et validés par le directeur de la publication avant de s'appliquer, avec historique et préavis de 30 jours aux abonnés en cours.
- **FR-025** : Le système DOIT importer les contenus existants par lots en statut « à vérifier », sans doublon, nettoyés comme un texte collé, en tâche de fond sans accès en ligne de commande requis, permettre leur vérification article par article, leur mise en ligne par lot des seuls articles vérifiés, et suivre l'avancement.
- **FR-026** : Le système DOIT gérer un rôle unique de directeur de la publication, qui voit tout le back-office, valide les prix, suit la reprise et peut dépublier, sans écrire ni publier.

## Entités
Article, Traduction d'article, Brève (deux langues), Version, Lot de reprise, Article repris, Prix d'une formule (proposé, validé), Bloc, Note interne, Rubrique (avec parente et responsable), Mot-clé, Auteur, Dossier, Média, Une, Utilisateur, Rôle, Rubrique autorisée, Journal d'audit, Correction, Droit de réponse, Commentaire, Signalement, Inscrit aux lettres, Envoi, Lecteur, Formule, Abonnement, Compte rattaché, Demande de renouvellement, Paiement, Justificatif de virement, Édition du jour, Code de secours, Lectures par heure, Emplacement, Campagne, Direct, Entrée de direct, Redirection.

## Critères de succès
- **SC-001** : Article lisible en moins de 3 s en 3G simulée (90 % des pages testées).
- **SC-002** : 0 article (hors brèves et articles repris, qui relèvent de SC-012) publié sans validation du rédacteur en chef sur 3 mois.
- **SC-003** : 100 % des articles programmés paraissent à 1 minute près.
- **SC-004** : Un journaliste formé propose un premier article en moins de 15 min.
- **SC-005** : Le site tient 500 lectures simultanées d'un même article sans erreur.
- **SC-006** : 0 accès payant ouvert sans paiement confirmé (Mobile Money confirmé par la passerelle, ou virement Entreprise enregistré avec justificatif).
- **SC-007** : 100 % des actions éditoriales présentes au journal d'audit.
- **SC-008** : Tout nouvel article figure au plan de site en moins de 5 min.
- **SC-009** : Une brève publiée paraît sur l'accueil en moins de 1 min.
- **SC-010** : Le PDF du jour est disponible à 6 h 15 au plus tard 95 % des jours, dans les deux langues.
- **SC-011** : 100 % des articles et brèves publiés après l'ouverture existent en français et en anglais.
- **SC-012** : 0 article repris visible sans avoir été marqué « vérifié ».
- **SC-013** : 0 prix appliqué sans validation du directeur de la publication.

## Hypothèses
- Hébergement Camoo mutualisé (PHP 8.1, MySQL 8), comme les autres projets TRU GROUP.
- Paiements par apisungku (Mobile Money seulement), SMS par teeeotp. Les virements Entreprise arrivent sur le compte bancaire de TRU GROUP, hors de l'outil ; l'outil n'enregistre que leur constat.
- Pas d'application mobile en v1 : site adapté au téléphone.
- La rédaction a les moyens de produire chaque contenu en français et en anglais (traduction humaine, relue) ; la charge de travail est à peu près doublée.
- Reprise : plusieurs milliers d'articles en français, à chiffrer à l'inventaire ; source et format à confirmer (ancien site, archives PDF).
- Pas de fichiers vidéo ou audio hébergés : l'hébergement mutualisé limite l'espace disque et la bande passante.

## Clarifications
### Session 2026-12-24
- Q : Nom, éditeur, ligne éditoriale ? → R : La Dépêche du Septentrion, TRU GROUP SARL (Maroua), quotidien d'information générale centré sur le Grand Nord.
- Q : Modèle économique ? → R : mixte, publicité et abonnements Essentiel, Intégral, Entreprise. Les prix restent à fixer (`[PRIX]` dans le prototype). *(Complétée le 2026-12-24 : prix gérés dans le back-office, voir la session des décisions.)*
- Q : Qui publie ? → R : le rédacteur en chef seul pour les articles ; le secrétariat de rédaction publie les brèves.
- Q : Moyens de paiement ? → R : Orange Money et MTN Mobile Money ; carte bancaire hors MVP.
- Q : Paywall ? → R : article marqué payant un par un ; pas de compteur d'articles gratuits.
- Q : Double vérification ? → R : code SMS via teeeotp à chaque connexion pour l'administrateur, le rédacteur en chef et le secrétariat de rédaction ; pas de lien de connexion pour eux. *(Complétée par la seconde analyse : le commercial a aussi le code SMS.)*

### Session 2026-12-24 (seconde analyse)
- Q : Renouvellement en Mobile Money ? → R : demande de paiement à chaque échéance (J-3), rappel à J0, 3 jours de grâce ; aucun prélèvement automatique ; l'essai se termine sans paiement.
- Q : Que sont les archives ? → R : les articles payants de plus de 12 mois, réservés à l'Intégral et à l'Entreprise.
- Q : La lettre du matin est-elle réservée aux abonnés ? → R : non, toutes les lettres sont gratuites.
- Q : Les brèves comptent-elles comme des articles ? → R : non : table, liste et circuit à part ; SC-002 ne les concerne pas.
- Q : Qui a le code SMS ? → R : administrateur, rédacteur en chef, secrétariat de rédaction et commercial (qui voit des données de paiement) ; 10 codes de secours par compte. Le modérateur n'en a pas : publier un commentaire n'est pas un acte éditorial.
- Q : Que garde le journal d'audit ? → R : qui, quoi, quand, les noms des champs modifiés ; jamais le corps du texte. La partie éditoriale n'est visible que du rédacteur en chef.
- Q : Contenu de l'édition PDF ? → R : une, articles de la veille par rubrique, éditorial et brèves en fin ; 40 pages au plus.

### Session 2026-12-24 (troisième analyse)
- Q : Comment nettoyer ce que saisissent les lecteurs ? → R : texte brut, aucune balise interprétée, liens non cliquables ; 2 000 caractères pour un commentaire, 5 000 pour un droit de réponse. Tests écrits d'abord (constitution VII).
- Q : Comment compter les lectures sans charger PHP ? → R : la balise ajoute une ligne à un fichier, sans base de données ; un cron importe ces lignes toutes les 5 min. Si Camoo donne accès au journal d'accès d'Apache, on lit plutôt celui-ci (image de 1 px).
- Q : Le rédacteur en chef peut-il publier un article encore en relecture ? → R : oui, par « Valider et publier », qui enregistre les deux étapes.
- Q : Le back-office mobile ? → R : validation rapide des articles et « Brève express » ; le reste se fait sur ordinateur.
- Q : Bloc carte ? → R : oui, carte intégrée par lien OpenStreetMap.

### Session 2026-12-24 (quatrième analyse)
- Q : Qui attribue les rôles de la rédaction ? → R : le rédacteur en chef seul *(complétée par les décisions du porteur : le directeur de la publication aussi, et lui seul nomme ou retire un rédacteur en chef)*. L'administrateur gère les comptes et les rôles Administrateur et Commercial. Pas de cumul entre un rôle de la rédaction et Administrateur ou Commercial. Le rédacteur en chef est prévenu de chaque changement.
- Q : Que voit chaque rôle à l'ouverture du back-office ? → R : la rédaction, le tableau de bord éditorial ; le commercial, « Abonnements & publicité » ; l'administrateur, « Utilisateurs & rôles ». Aucun contenu non publié pour ces deux derniers.
- Q : Comment paie la formule Entreprise ? → R : par virement sur facture. Le commercial enregistre le virement avec son justificatif ; le nombre de comptes est fixé par contrat ; prévenance à J-30 pour la facture.
- Q : La publicité attend-elle la V2 ? → R : non, elle passe au MVP, seule recette avant l'abonnement. Ce qui dépend d'un jalon non livré reste masqué.
- Q : « Urgent » ? → R : trois termes distincts : « prioritaire » (file de relecture, interne), « alerte » (notification aux lecteurs), « bandeau direct » (US14).
- Q : Paiement pendant la grâce ? → R : il prolonge à compter de l'échéance ; après la grâce, nouvelle période à compter du paiement.

### Session 2026-12-24 (décisions du porteur)
- Q : Langues ? → R : français et anglais ; tout contenu nouveau paraît dans les deux langues, publication simultanée. Anglais sous `/en/` ; back-office en français.
- Q : Prix des formules ? → R : gérés dans le back-office ; le commercial propose, le directeur de la publication valide ; préavis de 30 jours aux abonnés en cours.
- Q : Directeur de la publication ? → R : rôle à part, distinct du rédacteur en chef : voit tout, valide les prix, suit la reprise, attribue les rôles de la rédaction, peut dépublier ; n'écrit ni ne publie.
- Q : Reprise ? → R : volume important ; articles importés « à vérifier », vérifiés un par un, mis en ligne par lot des seuls vérifiés, suivi dans un écran Reprise. Les articles repris restent en français si aucune traduction n'existe.

### Session 2026-12-24 (cinquième analyse)
- Q : Qui nomme un rédacteur en chef ? → R : le directeur de la publication seul ; le rédacteur en chef attribue les autres rôles de la rédaction.
- Q : La mise en ligne par lot de la reprise contredit-elle l'interdiction de publier en lot ? → R : c'est une exception nommée : le lot ne contient que des articles vérifiés un par un. Les articles repris relèvent de SC-012, pas de SC-002.
- Q : Le contenu importé est-il nettoyé ? → R : oui, comme un texte collé, avec tests écrits d'abord.
- Q : Faut-il un accès en ligne de commande au serveur ? → R : non : l'import tourne par la file de jobs du cron, lancé depuis l'écran Reprise ; l'installation des premiers comptes passe par un script à usage unique. La ligne de commande sert seulement si Camoo la fournit.
- Q : Qui marque une langue « relue » ? → R : le secrétariat de rédaction ou le rédacteur en chef, jamais l'auteur de cette version.
- Q : Anciennes images sans crédit ? → R : crédit par défaut fixé par lot par le rédacteur en chef, inscrit au journal.
- Q : Baisse de prix ? → R : appliquée aux abonnés en cours dès leur prochaine échéance, sans préavis ; pas de suppléant au directeur de la publication.

### Encore ouvert
- **Q3 [NEEDS CLARIFICATION]** : source et format exacts des contenus à reprendre (ancien site, archives PDF), nombre d'articles, volume de publication par jour.
- Montants des prix au lancement : à saisir dans le back-office, ce n'est plus un point de spec.
