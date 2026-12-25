-- Publicité (US13, FR-013) : emplacements, campagnes programmées, affichages et clics par jour.
-- Séparée de la rédaction : aucune clé vers les articles, gérée par le commercial.

CREATE TABLE ad_slots (
    id {{pk}},
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    width INTEGER NOT NULL,
    height INTEGER NOT NULL,
    placement VARCHAR(160) NOT NULL
) {{engine}}
;;
-- Les 5 formats du MVP ; pas d'interstitiel ni de fenêtre surgissante (constitution IV)
INSERT INTO ad_slots (code, name, width, height, placement) VALUES
    ('haut', 'Bannière haute', 970, 90, 'Sous l''en-tête, sur toutes les pages'),
    ('pave', 'Pavé', 300, 250, 'Après le texte de l''article'),
    ('colonne', 'Grand angle', 300, 600, 'Colonne de l''accueil'),
    ('liste', 'Bannière de liste', 728, 90, 'Entre les articles d''une rubrique'),
    ('pied', 'Bannière mobile', 320, 100, 'Bas de page, avant le pied')
;;
CREATE TABLE campaigns (
    id {{pk}},
    slot_id {{fk}} NOT NULL,
    advertiser VARCHAR(120) NOT NULL,
    name VARCHAR(120) NOT NULL,
    image_path VARCHAR(120) NOT NULL,
    image_width INTEGER NOT NULL,
    image_height INTEGER NOT NULL,
    link_url VARCHAR(500) NOT NULL,
    alt_fr VARCHAR(160) NOT NULL,
    alt_en VARCHAR(160) NOT NULL,
    lang VARCHAR(5) NOT NULL DEFAULT 'tous', -- fr, en, tous
    starts_at DATETIME NOT NULL, -- UTC, minuit heure du Cameroun
    ends_at DATETIME NOT NULL, -- UTC, 23:59:59 heure du Cameroun
    weight INTEGER NOT NULL DEFAULT 1,
    status VARCHAR(12) NOT NULL DEFAULT 'active', -- active, suspendue
    created_by {{fk}} NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (slot_id) REFERENCES ad_slots (id)
) {{engine}}
;;
CREATE INDEX campaigns_dates ON campaigns (status, ends_at)
;;
CREATE TABLE ad_stats (
    campaign_id {{fk}} NOT NULL,
    day DATE NOT NULL, -- jour au Cameroun
    impressions INTEGER NOT NULL DEFAULT 0,
    clicks INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (campaign_id, day)
) {{engine}}
