-- Commentaires des lecteurs (US10, FR-010, FR-022) : texte brut, modération, signalements.
-- Visibles seulement à partir de la V2.

CREATE TABLE comments (
    id {{pk}},
    article_id {{fk}} NOT NULL,
    reader_id {{fk}} NULL, -- NULL si le lecteur a supprimé son compte
    lang VARCHAR(2) NOT NULL DEFAULT 'fr',
    body {{longtext}} NOT NULL, -- texte brut, 2 000 caractères au plus, jamais interprété
    status VARCHAR(12) NOT NULL DEFAULT 'en_attente', -- en_attente, publie, refuse, masque
    reason VARCHAR(255) NULL, -- motif du refus
    cleared_reports INTEGER NOT NULL DEFAULT 0, -- signalements déjà tranchés par un modérateur
    moderated_by {{fk}} NULL,
    moderated_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (article_id) REFERENCES articles (id)
) {{engine}}
;;
CREATE INDEX comments_article ON comments (article_id, status, created_at)
;;
CREATE INDEX comments_status ON comments (status, created_at)
;;
CREATE INDEX comments_reader ON comments (reader_id, created_at)
;;
CREATE TABLE comment_reports (
    id {{pk}},
    comment_id {{fk}} NOT NULL,
    reader_id {{fk}} NOT NULL,
    reason VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    UNIQUE (comment_id, reader_id), -- un signalement par lecteur
    FOREIGN KEY (comment_id) REFERENCES comments (id)
) {{engine}}
;;
-- Réglage de modération : « avant » (le commentaire attend un modérateur) ou « apres » (il paraît tout de suite)
CREATE TABLE comment_settings (
    id INTEGER NOT NULL PRIMARY KEY,
    mode VARCHAR(6) NOT NULL DEFAULT 'avant',
    updated_by {{fk}} NULL,
    updated_at DATETIME NULL
) {{engine}}
;;
INSERT INTO comment_settings (id, mode) VALUES (1, 'avant')
