<?php

declare(strict_types=1);

namespace App\Newsroom;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Time;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Status;
use App\Public\Listings;
use PDO;

/**
 * La une (US4, scénario 1) : positions ordonnées de l'accueil, composées par le rédacteur en chef,
 * avec une période d'affichage facultative. La réordonner ne republie aucun article.
 */
final class FrontPage
{
    public const MAX = 12;

    /** @var list<callable(): void> */
    private array $listeners = [];

    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit, private Listings $listings)
    {
    }

    public function onChange(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * Remplace la une. Chaque position : article_id, show_from et show_until facultatifs (heure du Cameroun).
     *
     * @param list<array{article_id: int|string, show_from?: ?string, show_until?: ?string}> $slots
     */
    public function compose(CurrentUser $user, array $slots): void
    {
        if (!$user->can('editorial.frontpage')) {
            throw ArticleRefused::forbidden('Seul le rédacteur en chef compose la une.');
        }
        $rows = [];
        $seen = [];
        foreach ($slots as $slot) {
            $id = (int) ($slot['article_id'] ?? 0);
            if ($id === 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $stmt = $this->pdo->prepare('SELECT status FROM articles WHERE id = ?');
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() !== Status::PUBLIE) {
                throw ArticleRefused::invalid('Seul un article publié peut aller à la une.');
            }
            $from = $this->when($slot['show_from'] ?? null);
            $until = $this->when($slot['show_until'] ?? null);
            if ($from !== null && $until !== null && $until <= $from) {
                throw ArticleRefused::invalid('La fin de la période d’affichage doit suivre son début.');
            }
            $rows[] = [$id, $from, $until];
        }
        if (count($rows) > self::MAX) {
            throw ArticleRefused::invalid('La une compte ' . self::MAX . ' positions au plus.');
        }
        $now = $this->clock->stamp();
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM front_slots');
            $insert = $this->pdo->prepare('INSERT INTO front_slots (position, article_id, show_from, show_until, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($rows as $i => [$id, $from, $until]) {
                $insert->execute([$i + 1, $id, $from, $until, $user->id, $now]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'une.composition', 'front', null, ['article_id', 'position']);
        foreach ($this->listeners as $listener) {
            $listener();
        }
    }

    /** @return list<array<string, mixed>> positions enregistrées, pour l'écran de composition */
    public function slots(): array
    {
        $rows = $this->pdo->query("SELECT f.*, t.title, a.status FROM front_slots f JOIN articles a ON a.id = f.article_id LEFT JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr' ORDER BY f.position")->fetchAll();

        return array_map(fn ($r) => $r + ['from_local' => Time::local($r['show_from'], 'Y-m-d\TH:i'), 'until_local' => Time::local($r['show_until'], 'Y-m-d\TH:i')], $rows);
    }

    /** @return list<array<string, mixed>> articles affichés maintenant à la une, dans l'ordre */
    public function current(string $lang): array
    {
        $now = $this->clock->stamp();

        return array_map(
            fn ($r) => ['id' => (int) $r['id']] + $r,
            $this->listings->cards($lang, 'JOIN front_slots f ON f.article_id = a.id', '(f.show_from IS NULL OR f.show_from <= ?) AND (f.show_until IS NULL OR f.show_until > ?)', [$now, $now], 'f.position', self::MAX),
        );
    }

    private function when(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return Time::toUtc($value) ?? throw ArticleRefused::invalid('Date de la période d’affichage invalide.');
    }
}
