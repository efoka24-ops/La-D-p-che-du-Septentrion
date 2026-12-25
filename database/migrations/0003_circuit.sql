-- Circuit de validation (T029, US3) et tâches périodiques du cron.

CREATE TABLE workflow_events (
    id {{pk}},
    subject_type VARCHAR(10) NOT NULL, -- article, breve
    subject_id {{fk}} NOT NULL,
    from_status VARCHAR(16) NOT NULL,
    to_status VARCHAR(16) NOT NULL,
    user_id {{fk}} NULL, -- vide pour le système (publication programmée)
    reason TEXT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users (id)
) {{engine}}
;;
CREATE INDEX workflow_events_subject ON workflow_events (subject_type, subject_id, id)
;;
-- Avis public d'une dépublication, dans chaque langue (le motif interne reste dans unpublish_reason)
ALTER TABLE articles ADD unpublish_notice_fr TEXT NULL
;;
ALTER TABLE articles ADD unpublish_notice_en TEXT NULL
;;
CREATE TABLE scheduled_runs (
    name VARCHAR(60) NOT NULL PRIMARY KEY,
    last_run_at DATETIME NOT NULL,
    last_error TEXT NULL
) {{engine}}
