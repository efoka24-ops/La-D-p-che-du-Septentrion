-- Comptes lecteurs (phase 15, FR-022) : séparés des comptes du back-office (table users),
-- un lecteur n'a jamais de droit éditorial. Données personnelles minimales (loi n° 2024/017).

CREATE TABLE readers (
    id {{pk}},
    email VARCHAR(190) NOT NULL UNIQUE,
    phone VARCHAR(20) NOT NULL UNIQUE, -- +237…, un numéro par compte
    name VARCHAR(80) NOT NULL, -- texte brut, nettoyé à la saisie
    password_hash VARCHAR(255) NOT NULL,
    lang VARCHAR(2) NOT NULL DEFAULT 'fr', -- fr, en : langue des e-mails et SMS
    email_verified_at DATETIME NULL,
    phone_verified_at DATETIME NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'actif', -- actif, suspendu
    consent_at DATETIME NOT NULL, -- acceptation de la politique de données
    preferences {{longtext}} NULL, -- JSON : lettres (US11), alertes, etc.
    trial_used_at DATETIME NULL, -- US12
    failed_logins INTEGER NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) {{engine}}
;;
-- Liens de vérification d'e-mail et de réinitialisation : seule l'empreinte du jeton est gardée
CREATE TABLE reader_tokens (
    id {{pk}},
    reader_id {{fk}} NOT NULL,
    purpose VARCHAR(10) NOT NULL, -- email, reset
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (reader_id) REFERENCES readers (id) ON DELETE CASCADE
) {{engine}}
;;
-- Codes SMS teeeotp de vérification du numéro : seul l'identifiant de demande est gardé
CREATE TABLE reader_phone_codes (
    id {{pk}},
    reader_id {{fk}} NOT NULL,
    request_id VARCHAR(80) NOT NULL,
    expires_at DATETIME NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (reader_id) REFERENCES readers (id) ON DELETE CASCADE
) {{engine}}
