-- Mots-clés, auteurs, dossiers, une et redirections (T038, US4).
-- Les 9 rubriques et 6 sous-rubriques du lancement sont créées par l'installation (Sections::seed).

CREATE TABLE tags (
    id {{pk}},
    name_fr VARCHAR(120) NOT NULL,
    name_en VARCHAR(120) NOT NULL,
    slug_fr VARCHAR(120) NOT NULL,
    slug_en VARCHAR(120) NOT NULL,
    description_fr TEXT NULL,
    description_en TEXT NULL,
    created_at DATETIME NOT NULL
) {{engine}}
;;
CREATE UNIQUE INDEX tags_slug_fr ON tags (slug_fr)
;;
CREATE UNIQUE INDEX tags_slug_en ON tags (slug_en)
;;
CREATE TABLE article_tags (
    article_id {{fk}} NOT NULL,
    tag_id {{fk}} NOT NULL,
    PRIMARY KEY (article_id, tag_id),
    FOREIGN KEY (article_id) REFERENCES articles (id),
    FOREIGN KEY (tag_id) REFERENCES tags (id)
) {{engine}}
;;
CREATE INDEX article_tags_tag ON article_tags (tag_id)
;;
CREATE TABLE authors (
    id {{pk}},
    user_id {{fk}} NULL, -- auteur lié ou non à un compte
    name VARCHAR(160) NOT NULL,
    slug_fr VARCHAR(160) NOT NULL,
    slug_en VARCHAR(160) NOT NULL,
    title_fr VARCHAR(160) NULL, -- fonction : « Correspondant à Garoua »
    title_en VARCHAR(160) NULL,
    bio_fr TEXT NULL,
    bio_en TEXT NULL,
    photo_media_id {{fk}} NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users (id)
) {{engine}}
;;
CREATE UNIQUE INDEX authors_slug_fr ON authors (slug_fr)
;;
CREATE UNIQUE INDEX authors_slug_en ON authors (slug_en)
;;
CREATE TABLE article_authors (
    article_id {{fk}} NOT NULL,
    author_id {{fk}} NOT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (article_id, author_id),
    FOREIGN KEY (article_id) REFERENCES articles (id),
    FOREIGN KEY (author_id) REFERENCES authors (id)
) {{engine}}
;;
CREATE INDEX article_authors_author ON article_authors (author_id)
;;
CREATE TABLE dossiers (
    id {{pk}},
    section_id {{fk}} NULL,
    title_fr VARCHAR(250) NOT NULL,
    title_en VARCHAR(250) NOT NULL,
    slug_fr VARCHAR(190) NOT NULL,
    slug_en VARCHAR(190) NOT NULL,
    intro_fr TEXT NULL,
    intro_en TEXT NULL,
    hero_media_id {{fk}} NULL,
    visible INTEGER NOT NULL DEFAULT 1,
    created_by {{fk}} NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (section_id) REFERENCES sections (id),
    FOREIGN KEY (created_by) REFERENCES users (id)
) {{engine}}
;;
CREATE UNIQUE INDEX dossiers_slug_fr ON dossiers (slug_fr)
;;
CREATE UNIQUE INDEX dossiers_slug_en ON dossiers (slug_en)
;;
CREATE TABLE dossier_articles (
    dossier_id {{fk}} NOT NULL,
    article_id {{fk}} NOT NULL,
    position INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (dossier_id, article_id),
    FOREIGN KEY (dossier_id) REFERENCES dossiers (id),
    FOREIGN KEY (article_id) REFERENCES articles (id)
) {{engine}}
;;
CREATE INDEX dossier_articles_article ON dossier_articles (article_id)
;;
-- Une : positions de l'accueil, avec période d'affichage facultative
CREATE TABLE front_slots (
    id {{pk}},
    position INTEGER NOT NULL,
    article_id {{fk}} NOT NULL,
    show_from DATETIME NULL,
    show_until DATETIME NULL,
    updated_by {{fk}} NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (article_id) REFERENCES articles (id)
) {{engine}}
;;
CREATE INDEX front_slots_position ON front_slots (position)
;;
CREATE TABLE redirects (
    id {{pk}},
    old_path VARCHAR(255) NOT NULL,
    new_path VARCHAR(255) NOT NULL,
    code INTEGER NOT NULL DEFAULT 301,
    created_at DATETIME NOT NULL
) {{engine}}
;;
CREATE UNIQUE INDEX redirects_old ON redirects (old_path)
;;
CREATE INDEX redirects_new ON redirects (new_path)
