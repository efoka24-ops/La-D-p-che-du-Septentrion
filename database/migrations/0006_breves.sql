-- Fil info : brèves, jamais des lignes d'articles (T043, US16, data-model règle 9).

CREATE TABLE briefs (
    id {{pk}},
    section_id {{fk}} NULL,
    text_fr VARCHAR(600) NOT NULL DEFAULT '', -- 300 caractères au plus, contrôlés par l'application
    text_en VARCHAR(600) NOT NULL DEFAULT '',
    source VARCHAR(200) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT 'brouillon', -- brouillon, propose, publie, depublie
    notify INTEGER NOT NULL DEFAULT 0,
    notified_at DATETIME NULL,
    created_by {{fk}} NOT NULL,
    published_by {{fk}} NULL,
    published_at DATETIME NULL,
    home_seen_at DATETIME NULL, -- première parution sur l'accueil (SC-009)
    corrected_at DATETIME NULL,
    unpublished_at DATETIME NULL,
    unpublish_reason VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (section_id) REFERENCES sections (id),
    FOREIGN KEY (created_by) REFERENCES users (id),
    FOREIGN KEY (published_by) REFERENCES users (id)
) {{engine}}
;;
CREATE INDEX briefs_status_published ON briefs (status, published_at)
