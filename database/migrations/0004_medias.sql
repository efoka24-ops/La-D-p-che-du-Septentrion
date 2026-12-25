-- Médiathèque (US5) : images importées (originaux hors racine web, tailles WebP publiques),
-- liens vidéo et son (aucun fichier hébergé), crédits, légendes et textes alternatifs bilingues, droits.

CREATE TABLE media (
    id {{pk}},
    kind VARCHAR(10) NOT NULL, -- image, video, audio
    original_path VARCHAR(255) NULL, -- relatif à storage/media (images)
    mime VARCHAR(40) NULL,
    width INTEGER NULL,
    height INTEGER NULL,
    bytes INTEGER NULL,
    hash CHAR(64) NULL, -- empreinte SHA-256 de l'image importée
    url VARCHAR(500) NULL, -- lien vidéo ou son
    service VARCHAR(20) NULL, -- youtube, facebook, soundcloud
    caption_fr TEXT NULL,
    caption_en TEXT NULL,
    alt_fr VARCHAR(300) NULL,
    alt_en VARCHAR(300) NULL,
    credit VARCHAR(200) NULL,
    rights VARCHAR(20) NOT NULL DEFAULT 'propriete', -- propriete, agence, usage_unique
    rights_until DATE NULL,
    crop TEXT NULL, -- recadrage (JSON : x, y, w, h en fractions)
    variant_key VARCHAR(12) NULL, -- change à chaque recadrage (adresses des tailles)
    created_by {{fk}} NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (created_by) REFERENCES users (id)
) {{engine}}
;;
CREATE INDEX media_kind ON media (kind, created_at)
;;
CREATE INDEX media_hash ON media (hash)
;;
CREATE TABLE media_variants (
    id {{pk}},
    media_id {{fk}} NOT NULL,
    width INTEGER NOT NULL,
    height INTEGER NOT NULL,
    path VARCHAR(255) NOT NULL, -- relatif à public/media
    bytes INTEGER NOT NULL,
    FOREIGN KEY (media_id) REFERENCES media (id)
) {{engine}}
;;
CREATE INDEX media_variants_media ON media_variants (media_id, width)
;;
-- Usage des médias par les articles (image principale et blocs image), tenu à jour à chaque enregistrement
CREATE TABLE article_media (
    article_id {{fk}} NOT NULL,
    media_id {{fk}} NOT NULL,
    role VARCHAR(10) NOT NULL, -- hero, body
    PRIMARY KEY (article_id, media_id, role),
    FOREIGN KEY (article_id) REFERENCES articles (id),
    FOREIGN KEY (media_id) REFERENCES media (id)
) {{engine}}
;;
CREATE INDEX article_media_media ON article_media (media_id)
