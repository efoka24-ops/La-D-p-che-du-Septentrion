<?php

declare(strict_types=1);

namespace App\Public;

use App\Newsroom\Blocks\BlockContext;
use Closure;
use PDO;

/** Contexte de rendu des blocs d'une page publique (ou de son aperçu), dans une langue. */
final class PageContext implements BlockContext
{
    /** @param (Closure(int, string): ?array)|null $media résolveur de la médiathèque */
    public function __construct(private PDO $pdo, private string $lang, private ?Closure $media = null)
    {
    }

    public function media(int $id): ?array
    {
        return $this->media ? ($this->media)($id, $this->lang) : null;
    }

    public function related(int $articleId): ?array
    {
        $slug = $this->lang === 'en' ? 'slug_en' : 'slug_fr';
        $name = $this->lang === 'en' ? 'name_en' : 'name_fr';
        $stmt = $this->pdo->prepare(
            "SELECT t.title, t.slug, COALESCE(p.$slug, s.$slug) AS section_slug, s.$name AS section_name
             FROM articles a JOIN article_translations t ON t.article_id = a.id AND t.lang = ?
             JOIN sections s ON s.id = a.section_id LEFT JOIN sections p ON p.id = s.parent_id
             WHERE a.id = ? AND a.status = 'publie' AND t.slug IS NOT NULL AND t.title <> ''"
        );
        $stmt->execute([$this->lang, $articleId]);
        $row = $stmt->fetch();

        return $row ? [
            'title' => (string) $row['title'],
            'url' => Urls::article($this->lang, (string) $row['section_slug'], (string) $row['slug']),
            'kicker' => (string) $row['section_name'],
        ] : null;
    }

    public function lang(): string
    {
        return $this->lang;
    }
}
