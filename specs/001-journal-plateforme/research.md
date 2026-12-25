# Recherche et décisions

| Sujet | Décision | Raison | Alternative écartée |
|---|---|---|---|
| Socle | PHP 8.1, Slim 4, Composer (dépendances livrées avec le code), MySQL 8 | Tourne sur Camoo, déjà maîtrisé (Sanara) | WordPress : rapide à démarrer, mais circuit de validation, paiement et sécurité à greffer par extensions ; à reconsidérer si Q3 révèle un site WordPress existant |
| Pages publiques | HTML rendu par le serveur (Twig, échappement automatique) | Référencement, vitesse en 3G | Application JavaScript : lente au premier affichage |
| Éditeur | Editor.js servi par le site, contenu stocké en blocs JSON | Rendu contrôlé bloc par bloc, pas de HTML libre | Éditeur HTML libre : risque d'injection |
| Texte enrichi des blocs | HTML Purifier, liste blanche (gras, italique, lien) | Le collage depuis Word apporte du code | Expressions régulières : contournables |
| Tenue de charge | Cache de pages HTML sur disque, servi directement par Apache | Un mutualisé limite les processus PHP simultanés | Redis : absent chez Camoo |
| Publication programmée | Cron chaque minute, plus vérification à chaque requête | Tient l'objectif même si le cron saute | Cron seul |
| Images | GD : WebP en 3 tailles, métadonnées retirées | Pages légères | Service d'images externe : coût |
| Recherche | MySQL FULLTEXT | Suffisant pour quelques dizaines de milliers d'articles | Moteur dédié : impossible sur mutualisé |
| Lettres d'information | Prestataire d'envoi en masse derrière une interface | Un mutualisé limite les envois par heure | SMTP de l'hébergeur : réservé aux e-mails unitaires |
| Paiement | apisungku | Passerelle commune déjà prévue pour tous les projets | Intégration directe de pawaPay : interdite par la règle de mutualisation |
| SMS | teeeotp | Service commun | Nouveau fournisseur |
| Direct | Fichier JSON régénéré à chaque entrée, lu toutes les 15 s | Pas de connexion permanente sur mutualisé | WebSocket |
| Audience | Compteur maison sans cookie, compté par heure puis agrégé chaque nuit ; « lecture complète » = balise de fin d'article atteinte | Pas de bandeau de consentement pour la mesure | Outil tiers avec traceurs ; « visiteurs uniques » et « temps moyen », impossibles sans identifiant |
| Publication des articles | Rédacteur en chef seul ; le secrétariat valide la relecture et publie les brèves | Un seul point de décision, conforme au circuit ; double vérification limitée à peu de comptes | Secrétariat qui publie : élargit les comptes à protéger et dilue la responsabilité |
| Double vérification | Code SMS à 6 chiffres via teeeotp, plus 10 codes de secours | Déjà prévu dans le prototype ; le service commun existe ; les rédacteurs ont tous un téléphone | Application d'authentification : plus sûre mais peu répandue chez les utilisateurs visés ; lien de connexion : contourne la double vérification |
| Paywall | Article marqué payant un par un | Aucun suivi du visiteur, cache HTML conservé, décision éditoriale claire | Compteur d'articles gratuits par mois : cookie et consentement, cache cassé, facile à contourner |
| Carte bancaire | Hors MVP | apisungku (pawaPay) ne traite que le Mobile Money ; l'essentiel des paiements locaux passe par Orange Money et MTN MoMo | Second prestataire dès le MVP : intégration, contrat et sécurité en plus |
| Vidéo et son | Par lien (YouTube, Facebook, SoundCloud) | Espace disque et bande passante limités sur mutualisé ; lecteurs adaptés au réseau lent | Hébergement des fichiers : coût et lenteur |
| Édition PDF du jour | mPDF, cron à 6 h | Bibliothèque PHP pure, compatible mutualisé | Chrome sans interface : impossible sur Camoo |
| Renouvellement | Demande de paiement initiée par le journal à J-3, rappel à J0, 3 jours de grâce | Le Mobile Money n’offre pas de prélèvement automatique ; la grâce évite de couper un abonné dont le réseau a manqué | Prélèvement automatique : indisponible ; rien avant l’échéance : trop de coupures |
| Archives | Articles payants de plus de 12 mois, réservés à l’Intégral | Règle simple à tester, donne un vrai avantage à l’Intégral | Archives = tout le site : ne distingue pas les formules |
| Mesure d’audience | Balise vers un fichier horaire (ou journal d’accès d’Apache), import toutes les 5 min, compteurs horaires conservés 48 h, agrégés chaque nuit | Les « plus lus sur 24 h » demandent une fenêtre glissante ; aucune donnée personnelle | Compteurs du jour seulement : « plus lus » faux en début de journée |
| Publicité mobile | Bannière 320 × 50 en bas d'écran | Ne masque pas le texte | Interstitiel : contraire au principe IV et pénalisé par Google |
| Attribution des rôles | Rédaction par le rédacteur en chef ou le directeur de la publication, rédacteur en chef nommé par le directeur de la publication seul ; Administrateur et Commercial par l'administrateur ; pas de cumul ; e-mail au rédacteur en chef et au directeur de la publication | Principe I : l'administrateur technique ne peut pas se donner un pouvoir éditorial | Administrateur qui attribue tous les rôles |
| Paiement Entreprise | Virement sur facture, enregistré par le commercial avec justificatif | Les entreprises et administrations paient sur facture ; apisungku ne traite que le Mobile Money | Mobile Money pour l'Entreprise : plafonds et pièces comptables inadaptés |
| Jalon de la publicité | Au MVP | Seule recette avant l'abonnement ; ne dépend d'aucun compte lecteur | En V2 avec l'abonnement |
| Langues | Français et anglais pour tout contenu nouveau, publication simultanée ; anglais sous `/en/` | Choix du porteur ; une seule adresse par langue, bien référencée | Sous-domaine `en.` : deux sites à gérer ; traduction automatique : qualité non garantie |
| Prix des formules | Proposés par le commercial, validés par le directeur de la publication, préavis 30 jours | Choix du porteur ; décision engageant le journal | Prix fixés dans le code |
| Directeur de la publication | Rôle à part, sans écriture ni publication | Responsable légal : doit tout voir et pouvoir retirer un contenu, sans court-circuiter le rédacteur en chef | Fusion avec le rédacteur en chef |
| Tâches longues sans ligne de commande | File de jobs exécutée par le cron chaque minute ; script d'installation à usage unique | Un mutualisé n'offre pas toujours SSH ; le déploiement se fait par FTP | Commandes `bin/console` obligatoires |
| Reprise | Import par lots en « à vérifier », vérification un par un, mise en ligne par lot des vérifiés | Volume important ; rien d'invérifié en ligne | Mise en ligne immédiate puis vérification |
| Fonctions non livrées | Masquées par un réglage par jalon, routes en 404 | Pas de bouton mort devant les lecteurs | Afficher « bientôt disponible » |

## À vérifier
- Limites Camoo : processus PHP simultanés, envois d’e-mails par heure, fréquence du cron, mémoire PHP pour mPDF, extensions GMP et OpenSSL pour les notifications web.
- Disponibilité d'apisungku en production (hébergement pas encore tranché d'après vos notes).
- Obligations légales d'un média en ligne au Cameroun : déclaration, directeur de publication, droit de réponse, données personnelles. À faire valider par un juriste.
