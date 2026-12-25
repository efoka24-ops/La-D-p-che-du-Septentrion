<?php

declare(strict_types=1);

namespace App\Public;

use App\Common\Time;
use PDO;

/**
 * Recherche dans tous les articles publiés, dans la langue de la page (T057, FR-007).
 * MySQL : index FULLTEXT (pertinence de MATCH … AGAINST) ; SQLite : mots cherchés un à un, titre d'abord.
 */
final class Search
{
    public const PER_PAGE = 20;

    public function __construct(private PDO $pdo, private Listings $listings)
    {
    }

    /** @return list<string> mots retenus (2 caractères au moins, 8 au plus) */
    public static function words(string $query): array
    {
        $query = mb_strtolower(trim(strip_tags($query)));
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_substr($query, 0, 120), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique(array_filter($words, fn ($w) => mb_strlen($w) >= 2))), 0, 8);
    }

    /**
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function search(string $lang, string $query, string $from = '', string $to = '', int $page = 1): array
    {
        $lang = $lang === 'en' ? 'en' : 'fr';
        $words = self::words($query);
        if ($words === []) {
            return ['total' => 0, 'items' => []];
        }
        $where = ["a.status = 'publie'", 't.lang = ?', 't.slug IS NOT NULL'];
        $params = [$lang];
        if ($from !== '' && ($utc = Time::toUtc($from . ' 00:00:00')) !== null) {
            $where[] = 'a.first_published_at >= ?';
            $params[] = $utc;
        }
        if ($to !== '' && ($utc = Time::toUtc($to . ' 23:59:59')) !== null) {
            $where[] = 'a.first_published_at <= ?';
            $params[] = $utc;
        }

        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $against = implode(' ', $words);
            $score = 'MATCH(t.title, t.lede, t.body_text) AGAINST(? IN NATURAL LANGUAGE MODE)';
            $where[] = "$score > 0";
            $scoreParams = [$against];
            $whereParams = [...$params, $against];
        } else {
            $parts = [];
            $scoreParts = [];
            $scoreParams = [];
            $whereParams = $params;
            foreach ($words as $word) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
                $parts[] = "(t.title LIKE ? ESCAPE '\\' OR t.lede LIKE ? ESCAPE '\\' OR t.body_text LIKE ? ESCAPE '\\')";
                array_push($whereParams, $like, $like, $like);
                $scoreParts[] = "(CASE WHEN t.title LIKE ? ESCAPE '\\' THEN 3 ELSE 0 END + CASE WHEN t.lede LIKE ? ESCAPE '\\' THEN 2 ELSE 0 END + CASE WHEN t.body_text LIKE ? ESCAPE '\\' THEN 1 ELSE 0 END)";
                array_push($scoreParams, $like, $like, $like);
            }
            $where[] = implode(' AND ', $parts);
            $score = implode(' + ', $scoreParts);
        }

        $sqlWhere = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM articles a JOIN article_translations t ON t.article_id = a.id WHERE $sqlWhere");
        $count->execute($whereParams);
        $total = (int) $count->fetchColumn();
        if ($total === 0) {
            return ['total' => 0, 'items' => []];
        }

        $offset = (max(1, $page) - 1) * self::PER_PAGE;
        $stmt = $this->pdo->prepare("SELECT a.id, $score AS score FROM articles a JOIN article_translations t ON t.article_id = a.id WHERE $sqlWhere ORDER BY score DESC, a.first_published_at DESC, a.id DESC LIMIT " . self::PER_PAGE . " OFFSET $offset");
        $stmt->execute([...$scoreParams, ...$whereParams]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return ['total' => $total, 'items' => []];
        }
        $cards = [];
        foreach ($this->listings->cards($lang, '', 'a.id IN (' . implode(',', $ids) . ')', [], limit: count($ids)) as $card) {
            $cards[(int) $card['id']] = $card;
        }

        return ['total' => $total, 'items' => array_values(array_filter(array_map(fn ($id) => $cards[$id] ?? null, $ids)))];
    }
}
