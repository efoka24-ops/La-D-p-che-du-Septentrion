# Routes principales

## Public (HTML en cache sauf mention)
Français à la racine, anglais sous `/en/` avec des slugs anglais (`/en/politics/{slug}`, `/en/news-wire`, `/en/subscribe`) ; chaque page déclare son équivalent (hreflang). `/rss.xml` et `/en/rss.xml`, plans de site par langue.
`/`, `/{rubrique}`, `/{rubrique}/{sous-rubrique}`, `/{rubrique}/{slug}`, `/dossier/{slug}`, `/fil-info`, `/auteur/{slug}`, `/tag/{slug}`, `/recherche?q=` (sans cache), `/abonnement`, `/rss.xml`, `/sitemap-news.xml`, `/sitemap.xml`, `/direct/{id}.json`

## Lecteur
`POST /lecteur/inscription`, `POST /lecteur/connexion`, `POST /lettres`, `GET /lettres/confirmer/{jeton}`, `GET /lettres/desabonner/{jeton}`, `POST /articles/{id}/commentaires`, `POST /abonnement` (formule, période, opérateur, numéro), `POST /abonnement/essai`, `GET /abonnement/statut/{id}`, `POST /abonnement/resilier`, `POST /abonnement/membres`, `DELETE /abonnement/membres/{id}`, `GET /edition-du-jour` et `GET /edition-du-jour/{date}.pdf` (sans cache, formule contrôlée), `GET /articles/{id}/suite` (sans cache, suite d'un article payant)

## Back-office (`/redaction`)
Connexion : mot de passe, puis code SMS pour l'administrateur, le directeur de la publication, le rédacteur en chef, le secrétariat de rédaction et le commercial (ou code de secours) ; pas de lien de connexion. `GET /redaction` redirige vers la page d'arrivée du rôle : `/redaction/tableau-de-bord` (rédaction et directeur de la publication), `/redaction/monetisation` (commercial), `/redaction/utilisateurs` (administrateur). Invitation : `GET /redaction/invitation/{jeton}` (72 h).

Articles : liste par statut (tous, publiés, en relecture, validés, programmés, brouillons, dépubliés, corbeille), créer, enregistrer, proposer, renvoyer, valider, programmer, publier, dépublier, corriger, historique, restaurer, corbeille et restauration (brouillons). Actions en lot : programmer, changer de rubrique, corbeille.

Brèves : créer, proposer, publier, dépublier. Une, rubriques et sous-rubriques, ordre du menu, mots-clés (fusion), auteurs, dossiers, médias, commentaires, droits de réponse, lettres, directs, formules, paiements, publicités, statistiques, utilisateurs et rubriques autorisées, audit.

Rôles : `POST /redaction/utilisateurs/{id}/roles` (rôles de la rédaction et rubriques : rédacteur en chef ou directeur de la publication ; Administrateur et Commercial : administrateur seul ; cumul refusé). Virements Entreprise (commercial) : `POST /redaction/abonnements/{id}/virements` (référence, montant, période, nombre de comptes, justificatif), `GET /redaction/paiements/{id}/justificatif`, `POST /redaction/paiements/{id}/annuler` (motif obligatoire).

Prix : `POST /redaction/formules/{id}/prix` (proposition, commercial), `POST /redaction/prix/{id}/valider` et `/refuser` (directeur de la publication, motif exigé pour un refus).

Reprise : `GET /redaction/reprise` (suivi par lot : directeur de la publication, rédacteur en chef), `POST /redaction/reprise/articles/{id}/verifier` et `/renvoyer` (secrétaire de rédaction, rédacteur en chef), `POST /redaction/reprise/lots/{id}/mettre-en-ligne` (rédacteur en chef, articles vérifiés seulement). `POST /redaction/reprise/lots` (lancer l'import d'un lot, rédacteur en chef) et `POST /redaction/reprise/lots/{id}/credit` (crédit par défaut des images, rédacteur en chef). L'import tourne en tâche de fond dans la file de jobs du cron, par paquets de 200, pour tenir dans les limites de Camoo ; `bin/console reprise:importer` fait la même chose si un accès en ligne de commande existe.

Installation : `/installation/{jeton}` crée le directeur de la publication et le premier rédacteur en chef, puis se désactive (jeton à usage unique, script supprimé après usage).

Les routes des jalons non livrés répondent 404 (réglages `features.v2`, `features.v3`).

Chaque route du back-office vérifie le rôle et, pour les contenus, la rubrique autorisée.

## Notifications entrantes
`POST /paiements/notification` : signature vérifiée, puis statut relu auprès d'apisungku.
