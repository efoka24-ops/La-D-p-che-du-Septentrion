<?php

declare(strict_types=1);

namespace App\Newsroom\Articles;

use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use PDO;

/**
 * Commentaires internes en marge d'un article (US2). Table à part, jamais lue par le site
 * public ni par l'aperçu (constitution III) : on peut y noter une source à protéger.
 */
final class ArticleNotes
{
    public const MAX = 2000;

    public function __construct(private PDO $pdo, private Clock $clock)
    {
    }

    public static function canWrite(CurrentUser $user): bool
    {
        return $user->can('editorial.write') || $user->can('editorial.review');
    }

    public function add(CurrentUser $user, int $articleId, string $body, ?string $lang, ?string $blockId): int
    {
        $body = trim(mb_substr(strip_tags($body), 0, self::MAX));
        if ($body === '') {
            throw ArticleRefused::invalid('La note est vide.');
        }
        $lang = in_array($lang, Articles::LANGS, true) ? $lang : null;
        $blockId = $blockId !== null ? (substr(preg_replace('/[^A-Za-z0-9_-]/', '', $blockId) ?? '', 0, 40) ?: null) : null;
        $this->pdo->prepare('INSERT INTO article_notes (article_id, lang, block_id, body, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$articleId, $lang, $blockId, $body, $user->id, $this->clock->stamp()]);

        return (int) $this->pdo->lastInsertId();
    }

    public function resolve(CurrentUser $user, int $articleId, int $noteId): void
    {
        $stmt = $this->pdo->prepare('SELECT user_id FROM article_notes WHERE id = ? AND article_id = ? AND resolved_at IS NULL');
        $stmt->execute([$noteId, $articleId]);
        $author = $stmt->fetchColumn();
        if ($author === false) {
            throw ArticleRefused::invalid('Note introuvable ou déjà résolue.');
        }
        if ((int) $author !== $user->id && !$user->can('editorial.review')) {
            throw ArticleRefused::forbidden('Seuls l’auteur de la note et le secrétariat de rédaction la résolvent.');
        }
        $this->pdo->prepare('UPDATE article_notes SET resolved_at = ?, resolved_by = ? WHERE id = ?')->execute([$this->clock->stamp(), $user->id, $noteId]);
    }

    /** @return list<array<string, mixed>> notes ouvertes d'abord */
    public function forArticle(int $articleId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT n.*, u.name AS user_name FROM article_notes n JOIN users u ON u.id = n.user_id
             WHERE n.article_id = ? ORDER BY (n.resolved_at IS NOT NULL), n.id'
        );
        $stmt->execute([$articleId]);

        return $stmt->fetchAll();
    }
}
