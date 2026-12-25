-- Corrections, errata et droit de réponse (US9, FR-009, constitution II).
-- Une mention publiée n'est jamais modifiée ni supprimée : on en ajoute une autre.

CREATE TABLE corrections (
    id {{pk}},
    subject_type VARCHAR(10) NOT NULL, -- article, brief
    subject_id {{fk}} NOT NULL,
    kind VARCHAR(12) NOT NULL, -- correction, erratum, mise_a_jour
    text_fr VARCHAR(1000) NOT NULL,
    text_en VARCHAR(1000) NOT NULL DEFAULT '',
    visible INTEGER NOT NULL DEFAULT 1,
    created_by {{fk}} NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (created_by) REFERENCES users (id)
) {{engine}}
;;
CREATE INDEX corrections_subject ON corrections (subject_type, subject_id, created_at)
;;
-- Registre des droits de réponse : texte reçu en texte brut, 5 000 caractères au plus
CREATE TABLE right_of_reply (
    id {{pk}},
    article_id {{fk}} NULL,
    article_url VARCHAR(500) NOT NULL DEFAULT '',
    requester_name VARCHAR(120) NOT NULL,
    requester_email VARCHAR(190) NOT NULL DEFAULT '',
    requester_phone VARCHAR(32) NOT NULL DEFAULT '',
    lang VARCHAR(2) NOT NULL DEFAULT 'fr',
    channel VARCHAR(12) NOT NULL DEFAULT 'formulaire', -- formulaire, courrier, email, autre
    body {{longtext}} NOT NULL,
    received_at DATETIME NOT NULL,
    due_at DATETIME NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'recu', -- recu, en_examen, publie, refuse
    decision_reason VARCHAR(500) NULL,
    published_at DATETIME NULL,
    handled_by {{fk}} NULL,
    reminded_at DATETIME NULL,
    created_by {{fk}} NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (article_id) REFERENCES articles (id),
    FOREIGN KEY (handled_by) REFERENCES users (id)
) {{engine}}
;;
CREATE INDEX right_of_reply_status_due ON right_of_reply (status, due_at)
;;
CREATE INDEX right_of_reply_article ON right_of_reply (article_id, status)
