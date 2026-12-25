<?php

declare(strict_types=1);

namespace App\Newsroom\Corrections;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Time;
use App\Newsroom\Articles\ArticleRefused;
use PDO;

/**
 * Corrections, errata et mises à jour datées, visibles sous un article publié ou une brève publiée
 * (US9 scénario 1, constitution II, contracts/workflow.md « correction de fond mentionnée sous l'article »).
 * Une mention n'est ni modifiée ni supprimée : une erreur dans une mention se corrige par une autre mention.
 */
final class Corrections
{
    public const KINDS = ['correction' => ['Correction', 'Correction'], 'erratum' => ['Erratum', 'Erratum'], 'mise_a_jour' => ['Mise à jour', 'Update']];
    public const MAX = 1000;

    /** @var list<callable(string, int): void> */
    private array $listeners = [];

    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit)
    {
    }

    /** Une mention a été ajoutée : le cache de la page (article) ou du fil (brève) s'y abonne. */
    public function onChange(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** @param array<string, mixed> $input kind, text_fr, text_en */
    public function add(CurrentUser $user, string $type, int $id, array $input): int
    {
        if (!$user->can('editorial.review')) {
            throw ArticleRefused::forbidden('Seuls le secrétariat de rédaction et le rédacteur en chef ajoutent une correction.');
        }
        if (!in_array($type, ['article', 'brief'], true)) {
            throw ArticleRefused::invalid('Type de contenu inconnu.');
        }
        $bilingual = $this->requirePublished($type, $id);
        $kind = (string) ($input['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            throw ArticleRefused::invalid('Choisissez correction, erratum ou mise à jour.');
        }
        $fr = self::plain((string) ($input['text_fr'] ?? ''));
        $en = self::plain((string) ($input['text_en'] ?? ''));
        if ($fr === '' || ($bilingual && $en === '')) {
            throw ArticleRefused::invalid($bilingual ? 'Rédigez la mention dans les deux langues.' : 'Rédigez la mention en français.');
        }
        if (mb_strlen($fr) > self::MAX || mb_strlen($en) > self::MAX) {
            throw ArticleRefused::invalid('Une mention fait 1 000 caractères au plus.');
        }
        $this->pdo->prepare('INSERT INTO corrections (subject_type, subject_id, kind, text_fr, text_en, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$type, $id, $kind, $fr, $en, $user->id, $this->clock->stamp()]);
        $correctionId = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'correction.ajout', $type, $id, ['kind', 'text_fr', 'text_en']);
        foreach ($this->listeners as $listener) {
            $listener($type, $id);
        }

        return $correctionId;
    }

    /** @return list<array{id: int, kind: string, label: string, text: string, created_at: string, date: string}> mentions visibles, la plus ancienne d'abord */
    public function forSubject(string $type, int $id, string $lang): array
    {
        return $this->forSubjects($type, [$id], $lang)[$id] ?? [];
    }

    /**
     * @param list<int> $ids
     * @return array<int, list<array{id: int, kind: string, label: string, text: string, created_at: string, date: string}>>
     */
    public function forSubjects(string $type, array $ids, string $lang): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $en = $lang === 'en';
        $stmt = $this->pdo->prepare('SELECT * FROM corrections WHERE subject_type = ? AND visible = 1 AND subject_id IN (' . implode(',', $ids) . ') ORDER BY created_at, id');
        $stmt->execute([$type]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['subject_id']][] = [
                'id' => (int) $row['id'],
                'kind' => (string) $row['kind'],
                'label' => self::KINDS[$row['kind']][$en ? 1 : 0] ?? (string) $row['kind'],
                'text' => (string) ($en && $row['text_en'] !== '' ? $row['text_en'] : $row['text_fr']),
                'created_at' => (string) $row['created_at'],
                'date' => Time::local($row['created_at']),
            ];
        }

        return $out;
    }

    /** Texte brut d'une mention : balises retirées, espaces resserrés. */
    public static function plain(string $input): string
    {
        $text = strip_tags(html_entity_decode(strip_tags($input), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** @return bool la mention doit-elle exister dans les deux langues */
    private function requirePublished(string $type, int $id): bool
    {
        if ($type === 'brief') {
            $stmt = $this->pdo->prepare('SELECT status FROM briefs WHERE id = ?');
            $stmt->execute([$id]);
            $status = $stmt->fetchColumn();
            if ($status === false) {
                throw ArticleRefused::invalid('Brève introuvable.');
            }
            if ($status !== 'publie') {
                throw ArticleRefused::conflict('Seule une brève publiée reçoit une mention de correction.');
            }

            return true;
        }
        $stmt = $this->pdo->prepare("SELECT a.status, (SELECT COUNT(*) FROM article_translations t WHERE t.article_id = a.id AND t.lang = 'en' AND t.slug IS NOT NULL) AS has_en FROM articles a WHERE a.id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw ArticleRefused::invalid('Article introuvable.');
        }
        if ($row['status'] !== 'publie') {
            throw ArticleRefused::conflict('Seul un article publié reçoit une mention de correction ; avant publication, corrigez le texte.');
        }

        return (int) $row['has_en'] > 0;
    }
}
