-- Socle (T010) : comptes, rôles, rubriques, invitations, codes, audit, jobs.
-- Dates stockées en UTC au format AAAA-MM-JJ HH:MM:SS.

CREATE TABLE users (
    id {{pk}},
    name VARCHAR(160) NOT NULL,
    email VARCHAR(190) NOT NULL,
    phone VARCHAR(32) NULL,
    password_hash VARCHAR(255) NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'invited', -- invited, active, suspended
    failed_logins INTEGER NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) {{engine}}
;;
CREATE UNIQUE INDEX users_email ON users (email)
;;
CREATE TABLE roles (
    id {{pk}},
    code VARCHAR(40) NOT NULL,
    label VARCHAR(80) NOT NULL,
    family VARCHAR(20) NOT NULL -- redaction, administration, commercial
) {{engine}}
;;
CREATE UNIQUE INDEX roles_code ON roles (code)
;;
INSERT INTO roles (code, label, family) VALUES
    ('directeur_publication', 'Directeur de la publication', 'redaction'),
    ('redacteur_en_chef', 'Rédacteur en chef', 'redaction'),
    ('secretaire_redaction', 'Secrétaire de rédaction', 'redaction'),
    ('journaliste', 'Journaliste', 'redaction'),
    ('contributeur', 'Contributeur', 'redaction'),
    ('moderateur', 'Modérateur', 'redaction'),
    ('administrateur', 'Administrateur', 'administration'),
    ('commercial', 'Commercial', 'commercial')
;;
CREATE TABLE user_roles (
    user_id {{fk}} NOT NULL,
    role_id {{fk}} NOT NULL,
    granted_by {{fk}} NULL,
    granted_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, role_id),
    FOREIGN KEY (user_id) REFERENCES users (id),
    FOREIGN KEY (role_id) REFERENCES roles (id)
) {{engine}}
;;
CREATE TABLE sections (
    id {{pk}},
    parent_id {{fk}} NULL,
    name_fr VARCHAR(120) NOT NULL,
    name_en VARCHAR(120) NOT NULL,
    slug_fr VARCHAR(120) NOT NULL,
    slug_en VARCHAR(120) NOT NULL,
    description_fr TEXT NULL,
    description_en TEXT NULL,
    manager_user_id {{fk}} NULL,
    menu_order INTEGER NOT NULL DEFAULT 0,
    visible INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (parent_id) REFERENCES sections (id),
    FOREIGN KEY (manager_user_id) REFERENCES users (id)
) {{engine}}
;;
CREATE UNIQUE INDEX sections_slug_fr ON sections (parent_id, slug_fr)
;;
CREATE UNIQUE INDEX sections_slug_en ON sections (parent_id, slug_en)
;;
CREATE TABLE user_sections (
    user_id {{fk}} NOT NULL,
    section_id {{fk}} NOT NULL,
    PRIMARY KEY (user_id, section_id),
    FOREIGN KEY (user_id) REFERENCES users (id),
    FOREIGN KEY (section_id) REFERENCES sections (id)
) {{engine}}
;;
CREATE TABLE invitations (
    id {{pk}},
    email VARCHAR(190) NOT NULL,
    name VARCHAR(160) NOT NULL,
    phone VARCHAR(32) NULL,
    role_code VARCHAR(40) NOT NULL,
    section_ids TEXT NULL, -- liste JSON
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    invited_by {{fk}} NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (invited_by) REFERENCES users (id)
) {{engine}}
;;
CREATE UNIQUE INDEX invitations_token ON invitations (token_hash)
;;
CREATE TABLE login_codes (
    id {{pk}},
    user_id {{fk}} NOT NULL,
    request_id VARCHAR(80) NOT NULL, -- identifiant de demande teeeotp : le code n'est jamais stocké ici
    expires_at DATETIME NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users (id)
) {{engine}}
;;
CREATE TABLE backup_codes (
    id {{pk}},
    user_id {{fk}} NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users (id)
) {{engine}}
;;
CREATE TABLE audit_logs (
    id {{pk}},
    user_id {{fk}} NULL,
    domain VARCHAR(20) NOT NULL, -- editorial, administration, connexion, abonnement
    action VARCHAR(60) NOT NULL,
    entity_type VARCHAR(40) NULL,
    entity_id VARCHAR(40) NULL,
    fields TEXT NULL, -- noms des champs modifiés (JSON), jamais leur contenu
    ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL
) {{engine}}
;;
CREATE INDEX audit_logs_domain ON audit_logs (domain, created_at)
;;
CREATE TABLE install_token_uses (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    action VARCHAR(40) NOT NULL,
    used_at DATETIME NOT NULL
) {{engine}}
;;
CREATE TABLE jobs (
    id {{pk}},
    queue VARCHAR(40) NOT NULL DEFAULT 'default',
    handler VARCHAR(120) NOT NULL,
    payload TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 5,
    available_at DATETIME NOT NULL,
    reserved_at DATETIME NULL,
    done_at DATETIME NULL,
    failed_at DATETIME NULL,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL
) {{engine}}
;;
CREATE INDEX jobs_due ON jobs (queue, done_at, failed_at, available_at)
