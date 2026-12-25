# Modèle de données (MySQL 8)

| Table | Champs principaux |
|---|---|
| `users`, `roles`, `user_roles` | nom, e-mail, téléphone (code SMS), hash Argon2id, verrouillage, statut ; rôles : administrateur, directeur de la publication (un seul compte actif), rédacteur en chef, secrétaire de rédaction, journaliste, contributeur, modérateur, commercial ; chaque attribution garde qui l'a faite et quand |
| `user_sections` | utilisateur, rubrique : rubriques autorisées (aucune ligne = toutes, pour les rôles qui en ont le droit) |
| `invitations` | e-mail, rôle, rubriques, jeton, expire le (72 h), utilisée le |
| `login_codes` | utilisateur, code haché, expire le (5 min), tentatives |
| `backup_codes` | utilisateur, code haché, utilisé le (10 par compte) |
| `audit_logs` | utilisateur, domaine (éditorial, administration, connexion, abonnement), action, entité, noms des champs modifiés, IP, date (ajout seul ; jamais le corps du texte) |
| `sections` | nom et slug en français et en anglais, description dans les deux langues, **parente** (2 niveaux), **responsable**, ordre du menu, visible au menu |
| `tags`, `authors` | nom et slug en français et en anglais, description ou présentation dans les deux langues ; auteur lié ou non à un compte |
| `dossiers`, `dossier_articles` | titre, slug et présentation en français et en anglais, rubrique ; liaison ordonnée |
| `articles` | rubrique, statut (dont « à vérifier », « vérifié » et « renvoyé » pour la reprise), origine (natif ou repris), lot de reprise, identifiant d'origine, date d'origine, **payant**, sponsorisé, commentaires ouverts, prioritaire (file de relecture, sans effet public), à la une, notification envoyée, publié le, mis à jour le, programmé le, mis à la corbeille le, verrou d'édition |
| `article_translations` | article, langue (fr, en), surtitre, titre, slug, chapeau, description, blocs JSON, rédigée par, relue par (secrétaire de rédaction ou rédacteur en chef, jamais le rédacteur de cette langue), relue le (effacé à toute modification) ; une ligne par langue |
| `article_versions` | article, langue, blocs JSON, auteur, date, motif |
| `article_notes` | article, auteur, texte, ancre dans le texte : interne uniquement |
| `article_tags`, `article_authors`, `related_articles` | liaisons |
| `workflow_events` | article ou brève, état avant, état après, utilisateur, motif, date |
| `briefs` | texte français et texte anglais (300 caractères chacun), source, rubrique, statut, auteur, publié le |
| `corrections` | article ou brève, type (correction, errata, dépublication), texte public en français et en anglais, date |
| `right_of_reply` | article, demandeur, texte brut (5 000 caractères au plus), reçu le, échéance, statut, décision |
| `media`, `media_variants` | type (image, document, lien vidéo, lien son), fichier ou URL, légende et texte alternatif en français et en anglais, crédit, droits (propriété, agence, usage unique), droits jusqu'au, empreinte ; tailles WebP |
| `front_slots` | position, article, de, à |
| `redirects` | ancienne adresse, nouvelle, code |
| `readers` | e-mail, téléphone, langue préférée (fr, en), vérifié, consentements, essai utilisé le |
| `comments`, `comment_reports` | article, lecteur, texte brut (2 000 caractères au plus), statut ; signalements |
| `newsletter_lists`, `newsletter_subscribers`, `newsletter_sends` | lettre du matin ou de rubrique ; e-mail, langue (fr, en), confirmé le ; envoi, articles, statut |
| `push_subscriptions` | lecteur ou anonyme, langue (fr, en), point d'accès, clés |
| `plans` | nom (Essentiel, Intégral, Entreprise), période (mois, an), prix en vigueur (lu dans `plan_prices`), comptes max, PDF du jour, accès aux archives (articles de plus de 12 mois), sans publicité, jours d'essai, statut |
| `plan_prices` | formule, période, montant FCFA, date d'effet, statut (en attente, validé, refusé), proposé par (commercial), décidé par (directeur de la publication), décidé le, motif du refus, préavis envoyé le |
| `subscriptions` | prix garanti jusqu'au, lecteur titulaire, formule, essai (oui ou non), comptes max du contrat (Entreprise, remplace celui de la formule), début, fin, fin de grâce (fin + 3 jours), statut (en attente, essai, active, en grâce, résiliée, échue), résiliée le |
| `renewal_requests` | abonnement, échéance, demande envoyée le (J-3), rappel envoyé le (J0), paiement lié, statut |
| `subscription_members` | abonnement, lecteur rattaché, ajouté le |
| `payments` | abonnement, moyen (Mobile Money, virement), référence apisungku (Mobile Money) ou référence bancaire (virement), opérateur (Orange Money, MTN MoMo), montant, statut vérifié, enregistré par (commercial, pour un virement), justificatif (fichier PDF ou image hors de la racine web), annulé le et motif, reçu envoyé le |
| `daily_editions` | date, langue (fr, en), fichier PDF, articles et brèves inclus, nombre de pages (40 au plus), produit le |
| `ad_slots`, `campaigns`, `ad_stats` | emplacement et format ; annonceur, visuel, lien, dates ; affichages et clics par jour |
| `live_blogs`, `live_entries` | direct ouvert ou clos ; entrée en français et en anglais, auteur, heure |
| `page_views_hourly` | article, heure, lectures, lectures complètes (aucune donnée personnelle) ; alimenté toutes les 5 min par import des fichiers de mesure (`storage/metrics/AAAAMMJJHH.log`, une ligne par événement, sans base de données à l'écriture) ; conservé 48 h, sert aux « plus lus » sur 24 h glissantes |
| `page_views_daily` | article, source, appareil (mobile ou non), jour, lectures, lectures complètes (agrégé chaque nuit depuis `page_views_hourly`) |
| `import_batches` | source (ancien site, archives PDF), fichier ou adresse, crédit par défaut des images (fixé par le rédacteur en chef), lancé par, début, fin, nombre importé, erreurs, mis en ligne le, mis en ligne par |
| `import_items` | lot, identifiant d'origine (unique par source), ancienne adresse, article créé, statut d'import seulement (importé, erreur), erreur ; l'état de vérification est celui de l'article (pas de doublon d'état) |
| `jobs` | file, charge, tentatives, disponible le |

## Règles
1. Un article ou une brève publié n'est jamais supprimé ni mis à la corbeille ; il est dépublié avec motif.
2. `slug` unique par article ; un changement, y compris le déplacement de rubrique, crée une redirection permanente.
3. Un paiement est unique par référence apisungku ; une notification en double est sans effet.
4. Toutes les dates sont stockées en UTC et affichées en heure du Cameroun.
5. Un média référencé par un article ne peut pas être supprimé.
6. Le nombre de `subscription_members` d'un abonnement ne dépasse jamais `subscriptions.comptes max du contrat` s'il est renseigné, sinon `plans.comptes max`.
7. `readers.essai utilisé le` est contrôlé par numéro de téléphone vérifié.
8. Un article payant de plus de 12 mois n'est lisible en entier que si la formule donne accès aux archives.
9. Une brève n'est jamais une ligne de `articles`.
10. `sections` est créée avec le socle, avant `user_sections` et `articles`, qui y font référence.
11. Un compte n'a jamais à la fois un rôle de la rédaction (directeur de la publication, rédacteur en chef, secrétaire de rédaction, journaliste, contributeur, modérateur) et le rôle Administrateur ou Commercial ; la règle est vérifiée par l'application et par un test.
12. Seul un rédacteur en chef ou le directeur de la publication crée ou modifie un `user_roles` de la rédaction ou un `user_sections` ; chaque changement écrit une ligne dans `audit_logs` et envoie un e-mail aux rédacteurs en chef actifs et au directeur de la publication. Seul le directeur de la publication nomme ou retire un rédacteur en chef. Le dernier rédacteur en chef actif ne peut pas perdre son rôle.
13. Un paiement par virement n'est jamais modifié ni supprimé : il est annulé avec motif. Il exige un justificatif et ne vaut que pour une formule Entreprise.
14. Renouvellement : un paiement reçu avant `fin de grâce` fait partir la nouvelle période de `fin` ; un paiement reçu après fait partir la nouvelle période du jour du paiement.
15. Un article natif n'est validé, programmé ou publié que si ses deux lignes `article_translations` existent et sont relues ; un article repris peut n'avoir que le français.
16. Un seul compte actif porte le rôle de directeur de la publication ; il n'est créé ou changé que par le script d'installation à usage unique.
17. Seul un `plan_prices` validé s'applique ; un abonné garde son prix (`prix garanti jusqu'au`) jusqu'à la première échéance située au moins 30 jours après la validation.
18. Un article repris n'est mis en ligne que s'il est « vérifié » ; son contenu passe par le même nettoyage que l'éditeur à l'import ; (source, identifiant d'origine) est unique, un import relancé ne crée pas de doublon ; l'ancienne adresse crée une `redirects`.
