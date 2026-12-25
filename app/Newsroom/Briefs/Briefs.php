<?php

declare(strict_types=1);

namespace App\Newsroom\Briefs;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Time;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Blocks\HtmlCleaner;
use PDO;

/**
 * Fil info (US16, FR-017, contracts/workflow.md « Brèves ») : 300 caractères par langue, source exigée.
 * Le journaliste rédige et propose ; le secrétariat et le rédacteur en chef publient, corrigent et retirent.
 */
final class Briefs
{
    public const MAX = 300;
    public const LABELS = ['brouillon' => 'Brouillon', 'propose' => 'Proposée', 'publie' => 'Publiée', 'depublie' => 'Retirée'];

    /** @var list<callable(string, int): void> */
    private array $listeners = [];

    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit, private HtmlCleaner $cleaner, private ?\App\Newsroom\Corrections\Corrections $corrections = null)
    {
    }

    /** Événements published, corrected, unpublished : le cache de l'accueil et du fil s'y abonne (US1). */
    public function onChange(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** @param array<string, mixed> $data */
    public function create(CurrentUser $user, array $data): int
    {
        if (!$user->can('editorial.write')) {
            throw ArticleRefused::forbidden('Vous n’avez pas le droit de rédiger une brève.');
        }
        $row = $this->clean($data);
        $now = $this->clock->stamp();
        $this->pdo->prepare('INSERT INTO briefs (section_id, text_fr, text_en, source, notify, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$row['section_id'], $row['text_fr'], $row['text_en'], $row['source'], $row['notify'], $user->id, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'breve.creation', 'brief', $id, ['text_fr', 'text_en', 'source']);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(CurrentUser $user, int $id, array $data): void
    {
        $brief = $this->load($id);
        $published = $brief['status'] === 'publie';
        if ($brief['status'] === 'depublie') {
            throw ArticleRefused::conflict('Une brève retirée ne se modifie plus.');
        }
        if ($published ? !$user->can('briefs.publish') : !$this->canEditDraft($user, $brief)) {
            throw ArticleRefused::forbidden($published ? 'Une brève publiée se corrige par le secrétariat ou le rédacteur en chef.' : 'Vous ne pouvez pas modifier cette brève.');
        }
        $row = $this->clean($data + $brief);
        $changed = array_keys(array_filter($row, fn ($v, $k) => (string) $v !== (string) $brief[$k], ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return;
        }
        $now = $this->clock->stamp();
        $sets = implode(', ', array_map(fn ($f) => "$f = ?", $changed));
        $values = array_map(fn ($f) => $row[$f], $changed);
        if ($published && array_intersect($changed, ['text_fr', 'text_en', 'source'])) {
            $sets .= ', corrected_at = ?';
            $values[] = $now;
        }
        $this->pdo->prepare("UPDATE briefs SET $sets, updated_at = ? WHERE id = ?")->execute([...$values, $now, $id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, $published ? 'breve.correction' : 'breve.modification', 'brief', $id, $changed);
        if ($published) {
            $this->emit('corrected', $id);
        }
    }

    public function propose(CurrentUser $user, int $id): void
    {
        $brief = $this->load($id);
        if ($brief['status'] !== 'brouillon') {
            throw ArticleRefused::conflict('Seul un brouillon se propose.');
        }
        if (!$this->canEditDraft($user, $brief)) {
            throw ArticleRefused::forbidden('Vous ne pouvez pas proposer cette brève.');
        }
        $this->requireComplete($brief);
        $this->transition($user, $brief, 'propose');
    }

    public function publish(CurrentUser $user, int $id): void
    {
        $brief = $this->load($id);
        if (!$user->can('briefs.publish')) {
            $this->audit->record($user->id, AuditLog::EDITORIAL, 'breve.transition_refusee', 'brief', $id, ['status']);
            throw ArticleRefused::forbidden('Seuls le secrétariat de rédaction et le rédacteur en chef publient les brèves ; proposez-la.');
        }
        if (!in_array($brief['status'], ['brouillon', 'propose'], true)) {
            throw ArticleRefused::conflict('Cette brève est déjà publiée ou retirée.');
        }
        $this->requireComplete($brief);
        $now = $this->clock->stamp();
        $this->pdo->prepare('UPDATE briefs SET published_by = ?, published_at = ? WHERE id = ?')->execute([$user->id, $now, $id]);
        $this->transition($user, $brief, 'publie');
        $this->emit('published', $id);
    }

    public function unpublish(CurrentUser $user, int $id, string $reason): void
    {
        $brief = $this->load($id);
        if (!$user->can('briefs.publish') && !$user->can('editorial.unpublish')) {
            throw ArticleRefused::forbidden('Vous ne pouvez pas retirer une brève.');
        }
        if ($brief['status'] !== 'publie') {
            throw ArticleRefused::conflict('Seule une brève publiée se retire.');
        }
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < 5) {
            throw ArticleRefused::invalid('Indiquez le motif du retrait.');
        }
        $this->pdo->prepare('UPDATE briefs SET unpublished_at = ?, unpublish_reason = ? WHERE id = ?')->execute([$this->clock->stamp(), mb_substr($reason, 0, 500), $id]);
        $this->transition($user, $brief, 'depublie', $reason);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'breve.depublication', 'brief', $id, ['status', 'unpublish_reason']);
        $this->emit('unpublished', $id);
    }

    /** Supprime un brouillon ou une brève proposée ; une brève publiée n'est jamais supprimée. */
    public function trash(CurrentUser $user, int $id): void
    {
        $brief = $this->load($id);
        if (!in_array($brief['status'], ['brouillon', 'propose'], true)) {
            throw ArticleRefused::conflict('Une brève publiée ne se supprime pas : retirez-la avec un motif.');
        }
        if (!$this->canEditDraft($user, $brief)) {
            throw ArticleRefused::forbidden('Vous ne pouvez pas supprimer cette brève.');
        }
        $this->pdo->prepare("DELETE FROM workflow_events WHERE subject_type = 'brief' AND subject_id = ?")->execute([$id]);
        $this->pdo->prepare('DELETE FROM briefs WHERE id = ?')->execute([$id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'breve.suppression', 'brief', $id);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM briefs WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return list<array<string, mixed>> liste du back-office, la plus récente d'abord */
    public function listFor(CurrentUser $user, string $status = '', int $limit = 100): array
    {
        $where = $status !== '' && isset(self::LABELS[$status]) ? 'WHERE b.status = ' . $this->pdo->quote($status) : '';
        $rows = $this->pdo->query("SELECT b.*, u.name AS author_name FROM briefs b JOIN users u ON u.id = b.created_by $where ORDER BY COALESCE(b.published_at, b.updated_at) DESC, b.id DESC LIMIT " . max(1, $limit))->fetchAll();

        return array_map(fn ($r) => $r + [
            'can_edit' => $r['status'] === 'publie' ? $user->can('briefs.publish') : ($r['status'] !== 'depublie' && $this->canEditDraft($user, $r)),
            'when_local' => Time::local($r['published_at'] ?? $r['updated_at']),
        ], $rows);
    }

    /**
     * Brèves du fil, avec leurs mentions de correction. Une brève retirée garde sa place avec un avis daté,
     * sans son texte ni le motif interne : un retrait n'est jamais silencieux (constitution II, US9).
     *
     * @return list<array{id: int, text: string, source: string, published_at: string, time: string, date: string, withdrawn: bool, withdrawn_date: string, withdrawn_time: string, corrections: list<array<string, mixed>>}>
     */
    public function published(string $lang, int $limit = 10, int $offset = 0): array
    {
        $column = $lang === 'en' ? 'text_en' : 'text_fr';
        $rows = $this->pdo->query("SELECT id, $column AS text, source, status, published_at, corrected_at, unpublished_at FROM briefs WHERE status IN ('publie', 'depublie') AND published_at IS NOT NULL ORDER BY published_at DESC, id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset))->fetchAll();
        $corrections = $this->corrections?->forSubjects('brief', array_map(fn ($r) => (int) $r['id'], $rows), $lang) ?? [];

        return array_map(function ($r) use ($corrections) {
            $withdrawn = $r['status'] === 'depublie';

            return [
                'id' => (int) $r['id'],
                'text' => $withdrawn ? '' : (string) $r['text'],
                'source' => $withdrawn ? '' : (string) $r['source'],
                'published_at' => (string) $r['published_at'],
                'corrected' => !$withdrawn && $r['corrected_at'] !== null,
                'time' => Time::local($r['published_at'], 'H:i'),
                'date' => Time::local($r['published_at'], 'd/m/Y'),
                'withdrawn' => $withdrawn,
                'withdrawn_date' => $withdrawn ? Time::local($r['unpublished_at'], 'd/m/Y') : '',
                'withdrawn_time' => $withdrawn ? Time::local($r['unpublished_at'], 'H:i') : '',
                'corrections' => $withdrawn ? [] : ($corrections[(int) $r['id']] ?? []),
            ];
        }, $rows);
    }

    /** L'accueil vient d'être servi : date la première parution des brèves publiées (SC-009). */
    public function markSeenOnHome(): void
    {
        $this->pdo->prepare("UPDATE briefs SET home_seen_at = ? WHERE status = 'publie' AND home_seen_at IS NULL")->execute([$this->clock->stamp()]);
    }

    /** Délai moyen, en secondes, entre la publication et la parution sur l'accueil (30 derniers jours). */
    public function averageDelay(): ?float
    {
        $since = $this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare('SELECT published_at, home_seen_at FROM briefs WHERE home_seen_at IS NOT NULL AND published_at >= ?');
        $stmt->execute([$since]);
        $delays = array_map(fn ($r) => max(0, strtotime($r['home_seen_at'] . ' UTC') - strtotime($r['published_at'] . ' UTC')), $stmt->fetchAll());

        return $delays === [] ? null : array_sum($delays) / count($delays);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{text_fr: string, text_en: string, source: string, section_id: ?int, notify: int}
     */
    private function clean(array $data): array
    {
        $row = [];
        foreach (['text_fr', 'text_en'] as $field) {
            $text = trim(preg_replace('/\s+/u', ' ', $this->cleaner->text((string) ($data[$field] ?? ''))) ?? '');
            if (mb_strlen($text) > self::MAX) {
                throw ArticleRefused::invalid('Une brève compte ' . self::MAX . ' caractères au plus (' . ($field === 'text_fr' ? 'français' : 'anglais') . ' : ' . mb_strlen($text) . ').');
            }
            $row[$field] = $text;
        }
        $row['source'] = mb_substr(trim($this->cleaner->text((string) ($data['source'] ?? ''))), 0, 200);
        $row['section_id'] = (int) ($data['section_id'] ?? 0) ?: null;
        $row['notify'] = (int) !empty($data['notify']);

        return $row;
    }

    /** @param array<string, mixed> $brief */
    private function requireComplete(array $brief): void
    {
        $missing = [];
        if ($brief['text_fr'] === '') {
            $missing[] = 'le texte français';
        }
        if ($brief['text_en'] === '') {
            $missing[] = 'le texte anglais';
        }
        if ($brief['source'] === '') {
            $missing[] = 'la source';
        }
        if ($missing !== []) {
            throw ArticleRefused::invalid('Il manque ' . implode(', ', $missing) . '.');
        }
    }

    /** @param array<string, mixed> $brief */
    private function canEditDraft(CurrentUser $user, array $brief): bool
    {
        return $user->can('briefs.publish') || ($user->can('editorial.write') && (int) $brief['created_by'] === $user->id);
    }

    /** @param array<string, mixed> $brief */
    private function transition(CurrentUser $user, array $brief, string $to, ?string $reason = null): void
    {
        $now = $this->clock->stamp();
        $this->pdo->prepare('UPDATE briefs SET status = ?, updated_at = ? WHERE id = ?')->execute([$to, $now, $brief['id']]);
        $this->pdo->prepare("INSERT INTO workflow_events (subject_type, subject_id, from_status, to_status, user_id, reason, created_at) VALUES ('brief', ?, ?, ?, ?, ?, ?)")
            ->execute([$brief['id'], $brief['status'], $to, $user->id, $reason, $now]);
        if ($to !== 'depublie') {
            $this->audit->record($user->id, AuditLog::EDITORIAL, $to === 'publie' ? 'breve.publication' : 'breve.proposition', 'brief', (int) $brief['id'], ['status']);
        }
    }

    /** @return array<string, mixed> */
    private function load(int $id): array
    {
        return $this->find($id) ?? throw ArticleRefused::invalid('Brève introuvable.');
    }

    private function emit(string $event, int $id): void
    {
        foreach ($this->listeners as $listener) {
            $listener($event, $id);
        }
    }
}
