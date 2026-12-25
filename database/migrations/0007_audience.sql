-- Mesure d'audience sans cookie (T054, FR-015) : aucune donnée personnelle, seulement des comptes.

CREATE TABLE page_views_hourly (
    article_id {{fk}} NOT NULL,
    hour DATETIME NOT NULL, -- début de l'heure, UTC
    source VARCHAR(16) NOT NULL DEFAULT 'direct', -- direct, search, social, newsletter, other
    mobile INTEGER NOT NULL DEFAULT 0,
    views INTEGER NOT NULL DEFAULT 0,
    completes INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (article_id, hour, source, mobile)
) {{engine}}
;;
CREATE INDEX page_views_hourly_hour ON page_views_hourly (hour)
;;
CREATE TABLE page_views_daily (
    article_id {{fk}} NOT NULL,
    day DATE NOT NULL,
    source VARCHAR(16) NOT NULL DEFAULT 'direct',
    mobile INTEGER NOT NULL DEFAULT 0,
    views INTEGER NOT NULL DEFAULT 0,
    completes INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (article_id, day, source, mobile)
) {{engine}}
;;
CREATE INDEX page_views_daily_day ON page_views_daily (day)
;;
-- Avancement de la lecture des fichiers storage/metrics/AAAAMMJJHH.log
CREATE TABLE metrics_files (
    name VARCHAR(32) NOT NULL PRIMARY KEY,
    read_offset INTEGER NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL
) {{engine}}
;;
-- « Les plus lus » sur 24 h, recalculés toutes les 15 min
CREATE TABLE most_read (
    position INTEGER NOT NULL PRIMARY KEY,
    article_id {{fk}} NOT NULL,
    views INTEGER NOT NULL,
    computed_at DATETIME NOT NULL
) {{engine}}
