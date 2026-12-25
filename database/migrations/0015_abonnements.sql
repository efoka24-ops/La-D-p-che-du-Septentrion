-- Abonnements et articles payants (US12, FR-012, FR-018, FR-019, FR-024, SC-006, SC-010).
-- Aucun accès payant sans paiement confirmé par la passerelle ou virement enregistré avec justificatif.

CREATE TABLE plans (
    id {{pk}},
    code VARCHAR(20) NOT NULL UNIQUE, -- essentiel, integral, entreprise
    name_fr VARCHAR(60) NOT NULL,
    name_en VARCHAR(60) NOT NULL,
    max_accounts INTEGER NULL, -- NULL : fixé par contrat (Entreprise)
    daily_pdf INTEGER NOT NULL DEFAULT 0,
    archives INTEGER NOT NULL DEFAULT 0, -- articles payants de plus de 12 mois
    ad_free INTEGER NOT NULL DEFAULT 0,
    trial_days INTEGER NOT NULL DEFAULT 0,
    payment VARCHAR(16) NOT NULL DEFAULT 'mobile_money', -- mobile_money, virement
    status VARCHAR(10) NOT NULL DEFAULT 'active'
) {{engine}}
;;
INSERT INTO plans (code, name_fr, name_en, max_accounts, daily_pdf, archives, ad_free, trial_days, payment) VALUES
    ('essentiel', 'Essentiel', 'Essential', 1, 0, 0, 0, 0, 'mobile_money'),
    ('integral', 'Intégral', 'Complete', 2, 1, 1, 1, 7, 'mobile_money'),
    ('entreprise', 'Entreprise', 'Business', NULL, 1, 1, 1, 0, 'virement')
;;
-- Prix proposés par le commercial, validés ou refusés par le directeur de la publication (FR-024).
-- Le prix au mois est proposé ; l'année vaut 10 mois (US12, scénario 2).
CREATE TABLE plan_prices (
    id {{pk}},
    plan_id {{fk}} NOT NULL,
    period VARCHAR(4) NOT NULL DEFAULT 'mois',
    amount INTEGER NOT NULL, -- FCFA
    effective_on DATE NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'en_attente', -- en_attente, valide, refuse
    proposed_by {{fk}} NOT NULL,
    proposed_at DATETIME NOT NULL,
    decided_by {{fk}} NULL,
    decided_at DATETIME NULL,
    refusal_reason VARCHAR(500) NULL,
    notice_sent_at DATETIME NULL,
    FOREIGN KEY (plan_id) REFERENCES plans (id)
) {{engine}}
;;
CREATE INDEX plan_prices_plan ON plan_prices (plan_id, status, effective_on)
;;
CREATE TABLE subscriptions (
    id {{pk}},
    reader_id {{fk}} NULL, -- titulaire (NULL si le compte a été supprimé)
    plan_id {{fk}} NOT NULL,
    period VARCHAR(4) NOT NULL DEFAULT 'mois', -- mois, an
    trial INTEGER NOT NULL DEFAULT 0,
    amount INTEGER NOT NULL DEFAULT 0, -- prix payé à la dernière échéance
    price_guaranteed_until DATETIME NULL,
    max_accounts INTEGER NULL, -- Entreprise : nombre de comptes du contrat
    starts_at DATETIME NULL,
    ends_at DATETIME NULL,
    grace_until DATETIME NULL, -- fin + 3 jours
    status VARCHAR(12) NOT NULL DEFAULT 'en_attente', -- en_attente, essai, active, en_grace, resiliee, echue
    cancelled_at DATETIME NULL,
    invoice_notice_sent_at DATETIME NULL, -- Entreprise : prévenance J-30 du commercial
    trial_offer_sent_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (plan_id) REFERENCES plans (id)
) {{engine}}
;;
CREATE INDEX subscriptions_reader ON subscriptions (reader_id, status)
;;
CREATE INDEX subscriptions_status ON subscriptions (status, ends_at)
;;
CREATE TABLE subscription_members (
    subscription_id {{fk}} NOT NULL,
    reader_id {{fk}} NOT NULL,
    added_at DATETIME NOT NULL,
    PRIMARY KEY (subscription_id, reader_id),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions (id) ON DELETE CASCADE
) {{engine}}
;;
CREATE INDEX subscription_members_reader ON subscription_members (reader_id)
;;
CREATE TABLE payments (
    id {{pk}},
    subscription_id {{fk}} NOT NULL,
    method VARCHAR(14) NOT NULL, -- mobile_money, virement
    purpose VARCHAR(16) NOT NULL DEFAULT 'souscription', -- souscription, renouvellement, virement
    reference VARCHAR(64) NOT NULL UNIQUE, -- notre référence, unique (garde-fou contre les doublons)
    gateway_id VARCHAR(64) NULL UNIQUE, -- identifiant apisungku
    bank_reference VARCHAR(80) NULL,
    operator VARCHAR(20) NULL, -- ORANGE_CMR, MTN_MOMO_CMR
    phone VARCHAR(20) NULL,
    amount INTEGER NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'en_attente', -- en_attente, confirme, echoue, annule
    period_start DATETIME NULL,
    period_end DATETIME NULL,
    recorded_by {{fk}} NULL, -- commercial (virement)
    proof_path VARCHAR(120) NULL, -- justificatif hors de la racine web
    confirmed_at DATETIME NULL,
    checked_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    cancelled_by {{fk}} NULL,
    cancel_reason VARCHAR(500) NULL,
    receipt_sent_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions (id)
) {{engine}}
;;
CREATE INDEX payments_status ON payments (status, created_at)
;;
CREATE TABLE renewal_requests (
    id {{pk}},
    subscription_id {{fk}} NOT NULL,
    due_at DATETIME NOT NULL,
    requested_at DATETIME NULL, -- J-3 : demande de paiement envoyée
    reminded_at DATETIME NULL, -- J0 : rappel SMS
    payment_id {{fk}} NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'envoyee', -- envoyee, payee, expiree
    created_at DATETIME NOT NULL,
    UNIQUE (subscription_id, due_at),
    FOREIGN KEY (subscription_id) REFERENCES subscriptions (id) ON DELETE CASCADE
) {{engine}}
;;
-- Notifications déjà reçues de la passerelle : une notification en double n'a aucun effet
CREATE TABLE payment_notifications (
    delivery_id VARCHAR(64) NOT NULL PRIMARY KEY,
    received_at DATETIME NOT NULL
) {{engine}}
;;
-- Essai unique par numéro, même après la suppression du compte : seule l'empreinte du numéro est gardée
CREATE TABLE trial_phones (
    phone_hash CHAR(64) NOT NULL PRIMARY KEY,
    used_at DATETIME NOT NULL
) {{engine}}
;;
CREATE TABLE subscription_settings (
    name VARCHAR(40) NOT NULL PRIMARY KEY,
    value VARCHAR(200) NOT NULL,
    updated_at DATETIME NOT NULL
) {{engine}}
;;
INSERT INTO subscription_settings (name, value, updated_at) VALUES ('free_blocks', '3', '2027-01-01 00:00:00')
;;
-- Édition PDF du jour, une par langue (FR-019, SC-010)
CREATE TABLE daily_editions (
    id {{pk}},
    day DATE NOT NULL, -- jour de parution (les articles sont ceux de la veille)
    lang VARCHAR(2) NOT NULL,
    status VARCHAR(10) NOT NULL, -- produite, vide
    file_path VARCHAR(120) NULL, -- relatif au dossier des éditions, hors racine web
    pages INTEGER NOT NULL DEFAULT 0,
    articles {{longtext}} NULL, -- JSON : identifiants des articles et brèves inclus
    produced_at DATETIME NOT NULL,
    UNIQUE (day, lang)
) {{engine}}
