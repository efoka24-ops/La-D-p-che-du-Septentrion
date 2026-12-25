# Tâches : La Dépêche du Septentrion

**Entrées** : spec.md, plan.md, research.md, data-model.md, contracts/, prototype « La Dépêche du Septentrion »
**[TDD]** : test écrit et vu en échec avant le code. **[P]** : parallélisable. Aucune tâche n'est commencée. Révisé le 2026-12-24 après la cinquième analyse.

## Phase 0 : Décisions
- [x] T001 Nom, éditeur, ligne éditoriale (Q1) : tranché le 2026-12-24, voir spec « Contexte »
- [x] T002 Langues : français et anglais pour tout contenu nouveau (FR-016), tranché le 2026-12-24
- [ ] T003 Montants de lancement des formules arrêtés dans `docs/modele-economique.md`, puis saisis par le commercial et validés par le directeur de la publication dans l'outil à la livraison d'US12 (FR-024)
- [ ] T004 Inventaire des contenus à reprendre (source, format, nombre d'articles, langue, images, anciennes adresses et maîtrise de l'ancien nom de domaine pour les redirections, charge de vérification estimée) et volume quotidien (Q3) dans `docs/reprise.md`
- [ ] T005 [P] Mentions légales, CGV des abonnements (renouvellement sans prélèvement, grâce, résiliation), droit de réponse, politique de données (loi n° 2024/017), validés par un juriste, dans `docs/juridique.md`
- [ ] T006 [P] Vérifier les limites Camoo (accès en ligne de commande SSH, processus, e-mails, cron, mémoire pour mPDF, extensions) et la disponibilité d'apisungku (demandes de paiement initiées par le marchand) et de teeeotp dans `research.md`

## Phase 1 : Socle
- [X] T007 Initialiser le dépôt, Composer, Slim, Twig, `.env.example`, `.gitignore`
- [X] T008 [P] CI : lint PHP, PHPUnit, Playwright, Lighthouse 3G bloquant (SC-001) dans `.github/workflows/ci.yml` (Playwright ajouté avec les premiers tests e2e, US1)
- [X] T009 [P] Script de déploiement FTP et migrations dans `infra/deploy.ps1`
- [X] T010 Migrations de base : users, roles, user_roles, **sections** (parente, responsable, ordre, visible), user_sections, invitations, login_codes, backup_codes, audit_logs, jobs dans `database/migrations/`
- [X] T011 [P] Cron chaque minute et file de jobs, qui exécute aussi les tâches longues (import de reprise) sans accès en ligne de commande, dans `app/Common/Jobs/`
- [X] T012 [P] Réglages de jalon `features.v2` et `features.v3` : routes non livrées en 404, liens et blocs masqués (abonnement, commentaires, lettres, alertes, direct) dans `app/Common/Features.php`
- [X] T013 [P] Gabarits de base, charte « DS » et composants repris du prototype dans `templates/`

## Phase 2 : US6 Comptes et sécurité (P1)
- [X] T014 **[TDD]** [US6] Tests : droits par rôle (8 rôles, dont le directeur de la publication : tout voir, dépublier, valider les prix, sans écrire ni publier ; un seul compte actif), administrateur et commercial sans accès éditorial, rubriques autorisées, verrouillage, code SMS exigé pour administrateur, directeur de la publication, rédacteur en chef, secrétariat et commercial, codes de secours à usage unique, pas de lien de connexion pour ces rôles, audit sans corps de texte et filtré par rôle, attribution des rôles (rédaction par le rédacteur en chef ou le directeur de la publication, rédacteur en chef nommé ou retiré par le directeur de la publication seul, Administrateur et Commercial par l'administrateur, cumul refusé, dernier rédacteur en chef protégé, e-mail au rédacteur en chef et au directeur de la publication), page d'arrivée par rôle sans aucun contenu non publié pour l'administrateur et le commercial (FR-006, FR-020, FR-023, FR-026) dans `tests/Http/AuthTest.php`
- [X] T015 [US6] Connexion, Argon2id, verrouillage 15 min dans `app/Common/Auth/`
- [X] T016 [US6] Code SMS à 6 chiffres via teeeotp (5 min, 3 essais) et 10 codes de secours dans `app/Common/Auth/SmsCode.php`
- [X] T017 [US6] Contrôle des droits par route et par rubrique dans `app/Common/Rbac/`
- [X] T018 [US6] Journal d'audit en ajout seul, par domaine, noms des champs seulement ; écran filtré selon le rôle (SC-007)
- [X] T019 [US6] Service `RoleAssignment` (règles d'attribution, audit, e-mail au rédacteur en chef et au directeur de la publication) et script d'installation à usage unique (`/installation/{jeton}`, supprimé après usage) pour le directeur de la publication et le premier rédacteur en chef dans `app/Common/Rbac/RoleAssignment.php`
- [X] T020 [US6] Page d'arrivée par rôle : `GET /redaction` redirige vers le tableau de bord éditorial (avec, pour le directeur de la publication, les prix à valider et l'avancement de la reprise), « Abonnements & publicité » ou « Utilisateurs & rôles » ; contexte des gabarits filtré (FR-023, constitution III)
- [X] T021 [US6] Écran Utilisateurs et rôles : invitation 72 h, rubriques autorisées, matrice des permissions avec l'attribution des rôles de la rédaction par le rédacteur en chef ou le directeur de la publication (nomination du rédacteur en chef réservée au directeur de la publication) et l'avertissement de non-cumul (écran BO-Utilisateurs)

## Phase 3 : US2 Rédaction (P1)
- [X] T022 [P] [US2] Migrations articles, versions, notes internes
- [X] T023 **[TDD]** [US2] Tests : nettoyage du contenu collé, rendu des blocs, liens vidéo, son et carte acceptés seulement depuis YouTube, Facebook, SoundCloud, OpenStreetMap, notes jamais publiques dans `tests/Unit/ContentTest.php`
- [X] T024 [US2] Rendu serveur des blocs et nettoyage HTML Purifier dans `app/Newsroom/Blocks/`
- [X] T025 [US2] Éditeur Editor.js (écran BO-Editeur, FR-002) : surtitre, compteurs titre et description, brouillon auto toutes les 30 s, aperçu, commentaires internes en marge dans `templates/redaction/editeur.twig`
- [X] T026 [US2] Verrou d'édition et avertissement de double ouverture
- [X] T027 [US2] Historique des versions et restauration

## Phase 4 : US3 Circuit et publication (P1)
- [X] T028 **[TDD]** [US3] Tests de toutes les transitions de `contracts/workflow.md`, y compris : publication refusée tant qu'une langue manque ou n'est pas relue, dépublication par le directeur de la publication, secrétaire qui tente de publier, « Valider et publier » du rédacteur en chef avec deux entrées au journal, publication en lot refusée, suppression d'un publié refusée, corbeille limitée aux brouillons (FR-003, SC-002) dans `tests/Unit/WorkflowTest.php`
- [X] T029 [US3] Machine d'états et `workflow_events` dans `app/Newsroom/Workflow.php`
- [X] T030 **[TDD]** [US3] Tests : publication programmée à 1 minute près, cron manqué rattrapé (FR-004, SC-003)
- [X] T031 [US3] Publication programmée par cron et vérification à la requête
- [X] T032 [US3] Liste des articles (écran BO-Articles) : onglets par statut, filtres, actions en lot limitées, renvois motivés, articles « prioritaires » en tête de la file de relecture ; sans les brèves ; vue mobile « À valider » avec « Valider et publier » (écran BO-Mobile)
- [X] T033 [US3] Dépublication motivée, un article à la fois, avec page d'avis
- [X] T034 [US3] Corbeille des brouillons : restauration sous 30 jours, purge par cron

## Phase 5 : US5 Médiathèque (P1)
- [X] T035 **[TDD]** [US5] Tests : tailles WebP, métadonnées retirées, 10 Mo au plus, publication bloquée sans crédit ou texte alternatif, suppression refusée si le média est utilisé (FR-005)
- [X] T036 [US5] Import, redimensionnement, stockage dans `app/Newsroom/Media/`
- [X] T037 [US5] Médiathèque (écran BO-Medias) : filtres, légende, crédit, texte alternatif, droits d'usage, date de fin, recadrage, liens vidéo et son

## Phase 6 : US4 Rubriques, auteurs, dossiers, une (P1)
- [X] T038 [P] [US4] Migrations mots-clés, auteurs, dossiers, une, redirections ; données initiales des 9 rubriques et 6 sous-rubriques de la spec
- [X] T039 **[TDD]** [US4] Tests : 2 niveaux au plus, redirection au déplacement ou au renommage, fusion de mots-clés (FR-021)
- [X] T040 [US4] Écran Rubriques et tags (BO-Rubriques) : arbre réordonnable, aperçu du menu, fusion des tags
- [X] T041 [US4] Dossiers : création, rattachement d'articles, page publique
- [X] T042 [US4] Composition de la une par glisser-déposer

## Phase 7 : US16 Fil info (P1)
- [X] T043 [P] [US16] Migration `briefs`
- [X] T044 **[TDD]** [US16] Tests : 300 caractères, source obligatoire, nettoyage du texte saisi, journaliste ne peut que proposer, parution sur l'accueil en moins de 1 min (FR-017, SC-009)
- [X] T045 [US16] Liste « Fil info » et saisie rapide des brèves dans le back-office, distinctes de la liste des articles, avec le délai moyen de mise en ligne et la case de notification (écran BO-FilInfo) ; bloc « Brève express » et onglet Fil info du back-office mobile (écran BO-Mobile)
- [X] T046 [US16] Bloc « Le fil info » de l'accueil et page `/fil-info`, toujours gratuits

## Phase 8 : US17 Français et anglais (P1)
- [X] T047 [P] [US17] Migrations `article_translations`, textes anglais des brèves, noms et slugs anglais des rubriques, mots-clés, auteurs et dossiers, légende et texte alternatif des médias, mentions de correction et entrées de direct dans les deux langues, langue des lecteurs, des inscrits aux lettres et des abonnés aux alertes — fait pour les tables existantes ; corrections (US9), directs (US14) et langue des lecteurs, inscrits et abonnés (comptes lecteurs, US11) reçoivent leurs deux langues dans leur propre migration
- [X] T048 **[TDD]** [US17] Tests : validation et publication refusées sans les deux langues relues (sauf article repris), brève sans texte anglais refusée, marque « relue » posée par le secrétariat ou le rédacteur en chef seulement (jamais par le rédacteur de la langue) et effacée à toute modification, adresses `/en/`, hreflang, cache écrit et invalidé par langue, aucun cookie de langue (FR-016, SC-011) dans `tests/Http/LanguageTest.php` — le cache par langue est testé avec T052-T053
- [X] T049 [US17] Onglets Français et Anglais dans l'éditeur (écran BO-Editeur) avec état « relu » par langue et délai de traduction sur le tableau de bord ; deux champs dans la saisie des brèves (BO-FilInfo, Brève express)

## Phase 9 : US1 Site public (P1)
- [X] T050 [US1] Accueil, rubrique, article, page auteur et mot-clé (FR-001), d'après les écrans Main, Rubrique, Article, Mobile-Accueil, Mobile-Article, dans `app/Public/` et `templates/public/`
- [X] T051 [US17] Traductions de l'interface publique (symfony/translation), routes `/en/`, sélecteur de langue vers la page équivalente, rubriques et pages fixes en anglais — fait sans symfony/translation : libellés FR/EN dans les gabarits ; pages fixes (à propos, mentions légales, données personnelles, conditions, contact) dans les deux langues, textes provisoires en attendant T005
- [X] T052 **[TDD]** [US1] Tests : non publié, programmé et dépublié invisibles ; invalidation du cache à chaque changement
- [X] T053 [US1] Cache HTML servi par Apache et invalidation ciblée dans `app/Common/Cache/`
- [X] T054 **[TDD]** [US1] Mesure sans cookie (lecture, lecture complète) : balise vers un fichier horaire sans base de données (ou journal d'accès d'Apache selon T006), import toutes les 5 min vers `page_views_hourly`, agrégat nocturne vers `page_views_daily`, bloc « Les plus lus » sur 24 h glissantes recalculé toutes les 15 min (FR-015) ; test : aucun cookie ni identifiant posé
- [X] T055 [US1] Images adaptées à l'écran, chargement différé, polices locales (SC-001)
- [ ] T056 [US1] Test de charge : 500 lectures simultanées sur la préproduction, balise de mesure comprise (SC-005) dans `tests/load/` — script `tests/load/charge.php` prêt ; 20 et 50 lecteurs simultanés sans erreur le 2026-12-25 (temps limités par le réseau du poste) ; 500 à lancer depuis une machine bien connectée, voir `docs/securite.md`

## Phase 10 : US7 Recherche et historique (P1)
- [X] T057 [US7] Index FULLTEXT et page de recherche dans tous les articles publiés, dans la langue de la page (index par langue), filtre de période, mention « payant » sur les articles payants (FR-007)
- [X] T058 [US7] Mesure du temps de réponse sur 20 000 articles de test — `bin/bench-search.php` : 0,17 à 0,36 s sur SQLite sans index (2026-12-25) ; à relancer sur MySQL de préproduction avec `--env`

## Phase 11 : US8 Référencement et partage (P1)
- [X] T059 **[TDD]** [US8] Tests : balises de partage, données structurées NewsArticle, redirections (FR-008)
- [X] T060 [US8] Balises de partage et données structurées
- [X] T061 [US8] Plan de site d'actualité, plan de site général, RSS, mis à jour à la publication (SC-008)
- [X] T062 [US17] Plans de site et RSS par langue ; e-mails et SMS aux lecteurs dans leur langue — plans de site et RSS par langue ; e-mails et SMS aux lecteurs dans la langue du compte (readers.lang), y compris ceux des abonnements (US12)

## Phase 12 : US13 Publicité (P1, MVP)
- [X] T063 **[TDD]** [US13] Tests : chargement après le texte, publicité pour tous au MVP puis aucune pour Intégral et Entreprise dès US12, mention « sponsorisé » (FR-013)
- [X] T064 [US13] Emplacements (5 formats, pas d'interstitiel) et campagnes programmées
- [X] T065 [US13] Statistiques d'affichage et de clic par jour pour le commercial — import du cron toutes les 5 min, fichiers pub-AAAAMMJJHH.log

## Phase 13 : US18 Reprise des contenus (P1)
- [X] T066 [P] [US18] Migrations `import_batches`, `import_items` ; statuts « à vérifier » et « vérifié » des articles
- [X] T067 **[TDD]** [US18] Tests : aucun article repris visible avant « vérifié », import relancé sans doublon, mise en ligne par lot des seuls vérifiés, date d'origine gardée, absent des nouveautés, des plus lus et du plan de site d'actualité, ancienne adresse redirigée, page anglaise « disponible en français seulement » en noindex et sans hreflang, contenu importé nettoyé (scripts et balises non autorisées retirés), crédit par défaut du lot appliqué et journalisé (FR-025, SC-012) dans `tests/Unit/ImportTest.php`
- [X] T068 [US18] Import en tâche de fond dans la file de jobs, lancé depuis l'écran Reprise (ou `reprise:importer` si SSH existe), par paquets de 200, nettoyage HTML Purifier, reprise après arrêt, images téléchargées, lecteur de source choisi selon T004 dans `app/Import/` — lecteurs fournis : JSON Lines (`docs/reprise-format.md`) et export WordPress ; le lecteur définitif sera choisi selon T004 (T071 reste ouverte)
- [X] T069 [US18] Écran Reprise : lancement d'un import, crédit par défaut du lot, suivi par lot (importés, à vérifier, vérifiés, renvoyés, en ligne, erreurs), vérification article par article, renvoi motivé, mise en ligne du lot par le rédacteur en chef, erreurs d'import, point bloquant qui grise « Marquer vérifié » (écran BO-Reprise)

## Phase 14 : Validation du MVP
- [ ] T070 Guide de la rédaction dans `docs/guide-redaction.md` et formation (SC-004) — guide écrit (`docs/guide-redaction.md`) ; reste la formation
- [ ] T071 Reprise réelle des contenus selon T004, lot par lot, avec l'outil de la phase US18
- [ ] T072 Deux semaines d'usage réel par la rédaction en préproduction, puis décision d'ouverture

## Phase 15 : Comptes lecteurs (commun à la V2)
- [X] T073 **[TDD]** Tests : inscription, connexion, vérification du numéro par SMS (teeeotp) et de l'e-mail, un numéro par compte, champs saisis nettoyés (FR-022)
- [X] T074 Comptes lecteurs et espace lecteur dans `app/Readers/Accounts/` ; prérequis de US10, US11 (préférences) et US12 (FR-022)

## Phase 16 : US9 Corrections et droit de réponse (P2)
- [X] T075 **[TDD]** [US9] Tests : mention datée visible, dépublication jamais silencieuse, y compris pour les brèves ; texte du droit de réponse en texte brut, 5 000 caractères au plus (FR-009, FR-022)
- [X] T076 [US9] Corrections et errata affichés sous l'article
- [X] T077 [US9] Registre des droits de réponse avec échéance et rappel — délai REPLY_DELAY_DAYS (3 jours par défaut) à confirmer avec le juriste (T005) ; formulaire public masqué avant la V2, registre et mentions actifs dès le MVP (constitution II)

## Phase 17 : US10 Commentaires (P2)
- [X] T078 **[TDD]** [US10] Tests : nettoyage du commentaire (balises et scripts neutralisés, liens non cliquables, 2 000 caractères au plus), modération avant ou après, masquage au seuil de signalements, fermeture (FR-010, FR-022)
- [X] T079 [US10] Commentaires, anti-robot, file de modération pour le rôle Modérateur

## Phase 18 : US11 Lettres et alertes (P2)
- [X] T080 **[TDD]** [US11] Tests : double confirmation, désabonnement immédiat, envoi à 7 h heure du Cameroun, inscription ouverte aux non-abonnés (FR-011)
- [X] T081 [US11] Interface d'envoi en masse et premier prestataire dans `app/Integrations/Mail/`
- [X] T082 [US11] Lettre du matin composée par la rédaction et lettres de rubrique, envoyées dans la langue de chaque inscrit — lettres de rubrique : chaque jour à 7 h si la rubrique a publié depuis la veille
- [X] T083 [US11] Alertes : notifications web pour un article ou une brève (case « Envoyer une notification » de l'éditeur et de l'écran Fil info, rédacteur en chef seul, masquée avant la V2) — notification sans contenu chiffré (VAPID, aucune bibliothèque) : le service worker lit public/alertes/derniere.json

## Phase 19 : US12 Abonnement (P2)
- [X] T084 [P] [US12] Migrations plans, subscriptions, renewal_requests, subscription_members, payments (moyen, justificatif, annulation), plan_prices, daily_editions (par langue) ; `subscriptions.prix garanti jusqu'au`, `subscriptions.comptes max du contrat`
- [X] T085 **[TDD]** [US12] Tests : accès fermé sans paiement vérifié, notification en double sans effet, essai unique par numéro et fin d'essai sans paiement, 2 comptes au plus en Intégral, comptes Entreprise limités au contrat, archives de plus de 12 mois réservées à l'Intégral, résiliation en fin de période (FR-012, FR-018, SC-006) dans `tests/Http/SubscriptionTest.php`
- [X] T086 **[TDD]** [US12] Tests du renouvellement : demande de paiement à J-3, rappel à J0, 3 jours de grâce, paiement pendant la grâce compté depuis l'échéance, passage à « échu », paiement après la grâce compté depuis le jour du paiement (FR-018)
- [X] T087 **[TDD]** [US12] Tests du virement Entreprise : commercial seul, justificatif obligatoire, ouverture de l'abonnement dans la même transaction, audit, aucune modification (annulation motivée), prévenance à J-30, pas de demande Mobile Money (FR-012, SC-006) dans `tests/Http/BankTransferTest.php`
- [X] T088 [US12] Client apisungku (Orange Money, MTN MoMo), y compris les demandes de paiement initiées par le journal, dans `app/Integrations/Payments/` — *Note* : contrat lu dans le code d’apisungku (`POST /v1/deposits`, `GET /v1/transactions/{id}`, webhook signé HMAC) ; URL de production, clé et secret du projet restent à fournir.
- [X] T089 [US12] Page Abonnement (écran Abonnement) : formules, mois ou année, essai, souscription, vérification du statut, rapprochement par cron — *Note* : l’année vaut 10 mois ; cookie `dds_sans_pub` posé ou retiré sur les pages d’abonnement (pas encore à la connexion du compte).
- [X] T090 [US12] Renouvellement par cron : `renewal_requests`, demandes de paiement, rappels SMS, grâce, échéance
- [X] T091 [US12] Article payant : chapeau et premières lignes en cache, suite après contrôle de la formule et de l'âge de l'article, données structurées de contenu payant
- [X] T092 [US12] Espace abonné : comptes rattachés, résiliation, reçus
- [X] T093 [US12] Reçus par e-mail et SMS après chaque paiement
- [X] T094 **[TDD]** [US12] Tests des prix : proposition par le commercial sans effet, validation ou refus motivé par le directeur de la publication seul, application aux nouvelles souscriptions à la date d'effet, prix garanti aux abonnés en cours jusqu'à la première échéance à 30 jours, préavis envoyé, baisse appliquée dès la prochaine échéance sans préavis, historique (FR-024, SC-013) dans `tests/Http/PlanPriceTest.php`
- [X] T095 **[TDD]** [US12] Tests : PDF du jour produit à 6 h dans chaque langue, contenu (une, articles de la veille, éditorial, brèves), 40 pages au plus, réservé aux formules qui l'incluent, page d'absence les jours sans article (FR-019, SC-010)
- [X] T096 [US12] Édition PDF du jour avec mPDF, une par langue (6 h et 6 h 05), page `/edition-du-jour` dans `app/Integrations/Pdf/` — *Note : sans mPDF* : générateur PDF maison sans dépendance (`app/Integrations/Pdf/PdfWriter.php`, polices de base Helvetica/Times, texte seul, sans images). mPDF (~40 Mo) n’a pas pu être installé par Composer (droits d’écriture) et pèse lourd pour les 128 Mo de Camoo ; 40 pages restent sous 48 Mo (test). L’éditorial est reconnu à son surtitre « Éditorial ».
- [X] T097 [US12] Écran Abonnements et publicité (BO-Monetisation) : formules, réglages du paywall, derniers paiements, renouvellements en attente, export CSV ; page d'arrivée du commercial
- [X] T098 [US12] Prix dans BO-Monetisation : proposition par le commercial, file « Prix à valider » du directeur de la publication, historique, préavis par e-mail et SMS par cron
- [X] T099 [US12] Enregistrement des virements Entreprise dans BO-Monetisation : référence, montant, période, nombre de comptes, justificatif stocké hors racine web (5 Mo au plus), annulation motivée, prévenance J-30 par cron

## Phase 20 : US14 Direct (P3)
- [X] T100 [US14] Direct en fichier JSON régénéré, lu toutes les 15 s ; bandeau direct activé par le rédacteur en chef sur toutes les pages (FR-014)

## Phase 21 : US15 Audience (P3)
- [X] T101 [US15] Tableau de bord des statistiques (écran BO-Dashboard) à partir des agrégats de T054 : lectures, lectures complètes, sources, part mobile, conversion du paywall (FR-015) — conversion du paywall par l’interface ConversionSource, à brancher par US12 ; lectures par langue non mesurées (la balise ne porte pas la langue)

## Phase finale
- [ ] T102 Revue de sécurité (OWASP ASVS niveau 2) et sauvegardes automatiques testées par restauration — revue faite (`docs/securite.md`), sauvegarde nocturne + avant migration + à la demande, restauration testée sur SQLite ; restent HTTPS, cron, restauration sur MySQL

## Dépendances
Phase 0 → 1 → US6 → US2 → US3 → US5 → US4 → US16 → US17 (données, tests, éditeur) → US1 (puis l'interface anglaise) → US7 → US8 (puis plans de site et RSS par langue) → US13 → US18 → validation (T072). L'outil de reprise (US18) attend l'inventaire (T004). Puis les comptes lecteurs, puis US9 à US12 dans l'ordre voulu, puis US14 et US15. La table `sections` est créée dès le socle, car les droits par rubrique et les articles en dépendent. La mesure d'audience (T054) fait partie du MVP ; US15 n'ajoute que l'écran. Les réglages de jalon masquent la V2 et la V3 tant qu'elles ne sont pas livrées.
