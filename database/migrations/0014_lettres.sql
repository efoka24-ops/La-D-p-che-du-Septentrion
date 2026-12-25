-- Lettres d'information et alertes (US11, FR-011) : gratuites, ouvertes à tous, double confirmation.
-- Aucun jeton en clair : confirmation par empreinte, désabonnement par lien signé (APP_KEY).

CREATE TABLE newsletter_lists (
    id {{pk}},
    code VARCHAR(40) NOT NULL UNIQUE, -- matin, rubrique-<id>
    kind VARCHAR(10) NOT NULL, -- matin, rubrique
    section_id {{fk}} NULL,
    active INTEGER NOT NULL DEFAULT 1
) {{engine}}
;;
INSERT INTO newsletter_lists (code, kind, section_id, active) VALUES ('matin', 'matin', NULL, 1)
;;
CREATE TABLE newsletter_subscribers (
    id {{pk}},
    email VARCHAR(190) NOT NULL UNIQUE,
    lang VARCHAR(2) NOT NULL DEFAULT 'fr',
    reader_id {{fk}} NULL,
    confirm_token_hash CHAR(64) NULL,
    confirm_sent_at DATETIME NULL,
    confirmed_at DATETIME NULL,
    consent_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) {{engine}}
;;
CREATE INDEX newsletter_subscribers_token ON newsletter_subscribers (confirm_token_hash)
;;
-- Lettres choisies ; confirmed_at reste vide tant que le lien de confirmation n'a pas été suivi
CREATE TABLE newsletter_subscriptions (
    subscriber_id {{fk}} NOT NULL,
    list_id {{fk}} NOT NULL,
    created_at DATETIME NOT NULL,
    confirmed_at DATETIME NULL,
    PRIMARY KEY (subscriber_id, list_id)
) {{engine}}
;;
-- Une édition : la lettre du matin composée par la rédaction, ou une lettre de rubrique automatique
CREATE TABLE newsletter_editions (
    id {{pk}},
    list_id {{fk}} NOT NULL,
    intro_fr {{longtext}} NULL,
    intro_en {{longtext}} NULL,
    article_ids VARCHAR(500) NOT NULL DEFAULT '[]',
    send_at DATETIME NULL, -- UTC
    status VARCHAR(12) NOT NULL DEFAULT 'brouillon', -- brouillon, programmee, envoi, envoyee, annulee
    total INTEGER NOT NULL DEFAULT 0,
    sent INTEGER NOT NULL DEFAULT 0,
    failed INTEGER NOT NULL DEFAULT 0,
    created_by {{fk}} NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL
) {{engine}}
;;
CREATE INDEX newsletter_editions_due ON newsletter_editions (status, send_at)
;;
-- Lignes d'envoi : une par inscrit, dans sa langue ; reprise après arrêt sur les lignes « a_envoyer »
CREATE TABLE newsletter_deliveries (
    edition_id {{fk}} NOT NULL,
    subscriber_id {{fk}} NOT NULL,
    lang VARCHAR(2) NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'a_envoyer', -- a_envoyer, envoye, echec, annule
    error VARCHAR(190) NULL,
    sent_at DATETIME NULL,
    PRIMARY KEY (edition_id, subscriber_id)
) {{engine}}
;;
CREATE INDEX newsletter_deliveries_status ON newsletter_deliveries (edition_id, status)
;;
-- Notifications web : anonymes ou liées à un lecteur ; rien d'autre que le point d'accès du navigateur
CREATE TABLE push_subscriptions (
    id {{pk}},
    endpoint_hash CHAR(64) NOT NULL UNIQUE,
    endpoint VARCHAR(600) NOT NULL,
    p256dh VARCHAR(120) NOT NULL DEFAULT '',
    auth VARCHAR(40) NOT NULL DEFAULT '',
    lang VARCHAR(2) NOT NULL DEFAULT 'fr',
    reader_id {{fk}} NULL,
    created_at DATETIME NOT NULL,
    last_success_at DATETIME NULL,
    failures INTEGER NOT NULL DEFAULT 0
) {{engine}}
;;
-- Une alerte par article ou par brève, jamais deux
CREATE TABLE alerts (
    id {{pk}},
    kind VARCHAR(10) NOT NULL, -- article, breve
    item_id {{fk}} NOT NULL,
    title_fr VARCHAR(300) NOT NULL,
    title_en VARCHAR(300) NOT NULL,
    url_fr VARCHAR(300) NOT NULL,
    url_en VARCHAR(300) NOT NULL,
    created_by {{fk}} NULL,
    created_at DATETIME NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'envoi', -- envoi, envoyee
    last_subscription_id {{fk}} NOT NULL DEFAULT 0,
    sent INTEGER NOT NULL DEFAULT 0,
    removed INTEGER NOT NULL DEFAULT 0,
    finished_at DATETIME NULL,
    UNIQUE (kind, item_id)
) {{engine}}
