-- Recherche dans les articles publiés, dans la langue de la page (T057, US7, FR-007).
-- MySQL : index FULLTEXT sur le titre, le chapeau et le texte de chaque traduction.
-- SQLite (tests) : recherche mot à mot, même résultat attendu.

{{mysql}} CREATE FULLTEXT INDEX article_translations_fulltext ON article_translations (title, lede, body_text)
;;
CREATE INDEX articles_status_first_published ON articles (status, first_published_at)
