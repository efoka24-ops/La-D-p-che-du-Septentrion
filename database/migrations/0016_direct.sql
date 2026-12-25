-- Direct et dernière minute (US14, FR-014, V3) : entrées dans les deux langues, publiées dans un
-- fichier JSON statique (public/direct/{id}.json) relu toutes les 15 s ; bandeau sur toutes les pages.

CREATE TABLE lives (
    id {{pk}},
    title_fr VARCHAR(200) NOT NULL,
    title_en VARCHAR(200) NOT NULL,
    section_id {{fk}} NULL,
    article_id {{fk}} NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'ouvert', -- ouvert, clos
    banner INTEGER NOT NULL DEFAULT 0, -- bandeau « En direct » activé par le rédacteur en chef
    opened_by {{fk}} NULL,
    opened_at DATETIME NOT NULL,
    closed_at DATETIME NULL,
    updated_at DATETIME NOT NULL
) {{engine}}
;;
CREATE INDEX lives_status ON lives (status, opened_at)
;;
CREATE TABLE live_entries (
    id {{pk}},
    live_id {{fk}} NOT NULL,
    text_fr TEXT NOT NULL,
    text_en TEXT NOT NULL,
    posted_at DATETIME NOT NULL,
    author_id {{fk}} NULL,
    pinned INTEGER NOT NULL DEFAULT 0,
    corrected_at DATETIME NULL, -- mention « corrigé à » affichée sous l'entrée
    FOREIGN KEY (live_id) REFERENCES lives (id)
) {{engine}}
;;
CREATE INDEX live_entries_live ON live_entries (live_id, posted_at)
