-- Reprise des contenus existants (US18, FR-025, SC-012). Les colonnes de reprise des articles
-- (origin, import_batch_id, source_key, original_published_at, return_reason) existent depuis 0002 ;
-- les états « a_verifier », « verifie » et « renvoye » sont ceux de contracts/workflow.md.

CREATE TABLE import_batches (
    id {{pk}},
    source VARCHAR(60) NOT NULL, -- nom de la source (ancien site, archives) : l'unicité des articles est par source
    format VARCHAR(10) NOT NULL, -- jsonl, wxr
    file_name VARCHAR(190) NOT NULL,
    file_path VARCHAR(255) NOT NULL, -- relatif à storage/imports
    base_url VARCHAR(255) NULL, -- pour les images en adresse relative
    section_id {{fk}} NOT NULL, -- rubrique par défaut quand celle d'origine est inconnue
    default_credit VARCHAR(200) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'en_attente', -- en_attente, en_cours, termine
    cursor_position INTEGER NOT NULL DEFAULT 0, -- prochain élément à lire : l'import reprend là où il s'est arrêté
    skipped INTEGER NOT NULL DEFAULT 0, -- déjà importés par un lot précédent
    launched_by {{fk}} NOT NULL,
    created_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    published_at DATETIME NULL,
    published_by {{fk}} NULL,
    FOREIGN KEY (section_id) REFERENCES sections (id),
    FOREIGN KEY (launched_by) REFERENCES users (id)
) {{engine}}
;;
CREATE TABLE import_items (
    id {{pk}},
    batch_id {{fk}} NOT NULL,
    source VARCHAR(60) NOT NULL,
    source_id VARCHAR(190) NOT NULL,
    old_url VARCHAR(500) NULL,
    article_id {{fk}} NULL,
    status VARCHAR(10) NOT NULL, -- importe, erreur (la vérification est l'état de l'article)
    error TEXT NULL,
    warnings TEXT NULL, -- images non récupérées, etc.
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (batch_id) REFERENCES import_batches (id),
    FOREIGN KEY (article_id) REFERENCES articles (id)
) {{engine}}
;;
CREATE UNIQUE INDEX import_items_source ON import_items (source, source_id)
;;
CREATE INDEX import_items_batch ON import_items (batch_id, status)
;;
CREATE INDEX articles_import_batch ON articles (import_batch_id, status)
