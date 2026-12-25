<?php

declare(strict_types=1);

namespace App\Newsroom\Articles;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Newsroom\Taxonomy\Authors;
use App\Newsroom\Taxonomy\Tags;

/** Mots-clés et signatures d'un article, réglés depuis l'éditeur (US4). */
final class ArticleLinks
{
    public function __construct(private Articles $articles, private Tags $tags, private Authors $authors, private AuditLog $audit)
    {
    }

    /**
     * Applique « tags » (noms séparés par des virgules) et « author_ids » s'ils sont présents.
     *
     * @param array<string, mixed> $body
     * @return list<string> champs modifiés
     */
    public function apply(CurrentUser $user, int $id, array $body): array
    {
        if (!array_key_exists('tags', $body) && !array_key_exists('author_ids', $body)) {
            return [];
        }
        $article = $this->articles->find($id) ?? throw ArticleRefused::invalid('Article introuvable.');
        if (($refusal = $this->articles->editRefusal($user, $article)) !== null) {
            throw ArticleRefused::forbidden($refusal);
        }
        $changed = [];
        if (array_key_exists('tags', $body)) {
            $before = array_map('intval', array_column($this->tags->forArticle($id), 'id'));
            $names = array_filter(array_map('trim', explode(',', (string) $body['tags'])), fn ($n) => $n !== '');
            $ids = $this->tags->ensure(array_slice(array_values($names), 0, 12));
            if ($this->sorted($ids) !== $this->sorted($before)) {
                $this->tags->setForArticle($id, $ids);
                $changed[] = 'tags';
            }
        }
        if (array_key_exists('author_ids', $body)) {
            $before = array_map('intval', array_column($this->authors->forArticle($id), 'id'));
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $body['author_ids']))));
            if ($ids !== $before) {
                $this->authors->setForArticle($id, $ids);
                $changed[] = 'authors';
            }
        }
        if ($changed !== []) {
            $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.reglages', 'article', $id, $changed);
        }

        return $changed;
    }

    /** @return array{tags: string, author_ids: list<int>, authors: list<array<string, mixed>>} */
    public function forEditor(int $id): array
    {
        return [
            'tags' => implode(', ', array_column($this->tags->forArticle($id), 'name_fr')),
            'author_ids' => array_map('intval', array_column($this->authors->forArticle($id), 'id')),
            'authors' => $this->authors->all(),
        ];
    }

    /** @param list<int> $ids */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
