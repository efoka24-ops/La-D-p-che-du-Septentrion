-- Articles (T022, US2) : une ligne commune, une traduction par langue, versions et notes internes.
-- Les colonnes de circuit, de reprise et de monétisation sont posées dès maintenant
-- pour éviter des modifications de table sur la base de production.

CREATE TABLE articles (
    id {{pk}},
    section_id {{fk}} NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'brouillon',
    -- brouillon, propose, relecture, valide, programme, publie, depublie, corbeille
    -- reprise : a_verifier, verifie, renvoye
    origin VARCHAR(10) NOT NULL DEFAULT 'natif', -- natif, repris
    import_batch_id {{fk}} NULL,
    source_key VARCHAR(190) NULL,
    original_published_at DATETIME NULL,
    hero_media_id {{fk}} NULL,
    paid INTEGER NOT NULL DEFAULT 0,
    sponsored INTEGER NOT NULL DEFAULT 0,
    comments_open INTEGER NOT NULL DEFAULT 1,
    priority INTEGER NOT NULL DEFAULT 0,
    notify INTEGER NOT NULL DEFAULT 0,
    notified_at DATETIME NULL,
    return_reason TEXT NULL,
    unpublish_reason TEXT NULL,
    proposed_at DATETIME NULL,
    scheduled_at DATETIME NULL,
    published_at DATETIME NULL,
    first_published_at DATETIME NULL,
    unpublished_at DATETIME NULL,
    trashed_at DATETIME NULL,
    lock_user_id {{fk}} NULL,
    lock_expires_at DATETIME NULL,
    created_by {{fk}} NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (section_id) REFERENCES sections (id),
    FOREIGN KEY (created_by) REFERENCES users (id),
    FOREIGN KEY (lock_user_id) REFERENCES users (id)
) {{engine}}
;;
CREATE INDEX articles_status ON articles (status, updated_at)
;;
CREATE INDEX articles_section ON articles (section_id, status, published_at)
;;
CREATE INDEX articles_scheduled ON articles (status, scheduled_at)
;;
CREATE TABLE article_translations (
    id {{pk}},
    article_id {{fk}} NOT NULL,
    lang CHAR(2) NOT NULL, -- fr, en
    kicker VARCHAR(120) NOT NULL DEFAULT '',
    title VARCHAR(250) NOT NULL DEFAULT '',
    slug VARCHAR(190) NULL, -- posé au premier titre ; unique par langue
    lede TEXT NULL,
    description VARCHAR(300) NOT NULL DEFAULT '',
    blocks {{longtext}} NULL, -- blocs nettoyés (JSON)
    body_text {{longtext}} NULL, -- texte brut des blocs, pour la recherche
    written_by {{fk}} NULL,
    reviewed_by {{fk}} NULL,
    reviewed_at DATETIME NULL, -- effacé à toute modification de cette langue
    ready_at DATETIME NULL, -- première fois que la langue est complète (délai de traduction)
    updated_by {{fk}} NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (article_id) REFERENCES articles (id),
    FOREIGN KEY (written_by) REFERENCES users (id),
    FOREIGN KEY (reviewed_by) REFERENCES users (id)
) {{engine}}
;;
CREATE UNIQUE INDEX article_translations_lang ON article_translations (article_id, lang)
;;
CREATE UNIQUE INDEX article_translations_slug ON article_translations (lang, slug)
;;
CREATE TABLE article_versions (
    id {{pk}},
    article_id {{fk}} NOT NULL,
    lang CHAR(2) NOT NULL,
    payload {{longtext}} NOT NULL, -- surtitre, titre, slug, chapeau, description, blocs (JSON)
    user_id {{fk}} NOT NULL,
    reason VARCHAR(200) NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (article_id) REFERENCES articles (id),
    FOREIGN KEY (user_id) REFERENCES users (id)
) {{engine}}
;;
CREATE INDEX article_versions_article ON article_versions (article_id, lang, id)
;;
-- Notes internes : jamais lues par le site public (constitution III, plan point 7)
CREATE TABLE article_notes (
    id {{pk}},
    article_id {{fk}} NOT NULL,
    lang CHAR(2) NULL,
    block_id VARCHAR(40) NULL,
    body TEXT NOT NULL,
    user_id {{fk}} NOT NULL,
    created_at DATETIME NOT NULL,
    resolved_at DATETIME NULL,
    resolved_by {{fk}} NULL,
    FOREIGN KEY (article_id) REFERENCES articles (id),
    FOREIGN KEY (user_id) REFERENCES users (id)
) {{engine}}
;;
CREATE INDEX article_notes_article ON article_notes (article_id, resolved_at)
