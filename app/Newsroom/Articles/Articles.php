<?php

declare(strict_types=1);

namespace App\Newsroom\Articles;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Rbac\Roles;
use App\Common\Rbac\SectionAccess;
use App\Common\Text\Slug;
use App\Common\Time;
use App\Newsroom\Blocks\BlockCleaner;
use App\Newsroom\Blocks\BlockRenderer;
use App\Newsroom\Blocks\Cleaned;
use App\Newsroom\Blocks\HtmlCleaner;
use PDO;

/**
 * Articles de la rédaction (US2) : création, droits de lecture et d'écriture, enregistrement
 * nettoyé par langue, verrou d'édition, versions restaurables.
 * Les changements d'état passent par Workflow (US3).
 */
final class Articles
{
    public const LANGS = ['fr', 'en'];
    public const LOCK_SECONDS = 120;
    /** Les brouillons automatiques d'une même personne sont regroupés dans une version sur 10 min. */
    public const VERSION_WINDOW = 600;
    public const TITLE_ADVISED = 90;
    public const DESCRIPTION_ADVISED = 160;

    private const TEXT_LIMITS = ['kicker' => 120, 'title' => 250, 'lede' => 1000, 'description' => 300];
    private const CONTENT = ['kicker', 'title', 'slug', 'lede', 'description', 'blocks'];
    private const FLAGS = ['priority', 'sponsored', 'paid', 'comments_open', 'notify']; // notify : filtré par EditorController (rédacteur en chef, V2)

    /** @var list<callable(array<string, mixed>, CurrentUser, list<string>): void> */
    private array $listeners = [];
    /** @var list<callable(int): (callable|null)> */
    private array $beforeHooks = [];

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private SectionAccess $sections,
        private BlockCleaner $cleaner,
        private BlockRenderer $renderer,
        private HtmlCleaner $html,
        private AuditLog $audit,
    ) {
    }

    /**
     * Appelé après chaque modification du contenu (article, utilisateur, champs modifiés) :
     * le circuit renvoie un article validé en relecture, le cache se régénère pour un publié.
     */
    public function onChange(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * Appelé avant un enregistrement qui modifie l'article (id) ; la fonction rendue, s'il y en a une,
     * est appelée après : les redirections comparent ainsi les adresses avant et après.
     */
    public function beforeChange(callable $hook): void
    {
        $this->beforeHooks[] = $hook;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.*, s.name_fr AS section_name, s.slug_fr AS section_slug_fr, s.slug_en AS section_slug_en, s.parent_id AS section_parent_id,
                    u.name AS created_by_name, l.name AS lock_user_name
             FROM articles a JOIN sections s ON s.id = a.section_id JOIN users u ON u.id = a.created_by
             LEFT JOIN users l ON l.id = a.lock_user_id WHERE a.id = ?'
        );
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return array<string, array<string, mixed>> traductions indexées par langue */
    public function translations(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.*, w.name AS written_by_name, r.name AS reviewed_by_name FROM article_translations t
             LEFT JOIN users w ON w.id = t.written_by LEFT JOIN users r ON r.id = t.reviewed_by WHERE t.article_id = ?'
        );
        $stmt->execute([$id]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[$row['lang']] = $row;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function translation(int $id, string $lang): array
    {
        return $this->translations($id)[$lang] ?? throw ArticleRefused::invalid('Langue inconnue.');
    }

    public function canRead(CurrentUser $user, array $article): bool
    {
        return $user->can('editorial.read') && $this->sections->allows($user, (int) $article['section_id']);
    }

    /** Motif du refus d'écriture, ou null si l'écriture est permise. */
    public function editRefusal(CurrentUser $user, array $article): ?string
    {
        if (!$user->can('editorial.write') || !$this->sections->allows($user, (int) $article['section_id'])) {
            return 'Vous n’avez pas le droit de modifier cet article.';
        }
        if ($this->contributorOnly($user) && (int) $article['created_by'] !== $user->id) {
            return 'Un contributeur ne modifie que ses propres textes.';
        }

        return match ($article['status']) {
            Status::CORBEILLE => 'Cet article est à la corbeille : restaurez-le pour le modifier.',
            Status::PUBLIE, Status::DEPUBLIE => $user->can('editorial.review') ? null : 'Un article publié n’est corrigé que par le secrétariat de rédaction ou le rédacteur en chef.',
            Status::VERIFIE => $user->can('editorial.review') ? null : 'Cet article repris est déjà vérifié.',
            default => null,
        };
    }

    public function canEdit(CurrentUser $user, array $article): bool
    {
        return $this->editRefusal($user, $article) === null;
    }

    public function create(CurrentUser $user, int $sectionId): int
    {
        if (!$user->can('editorial.write') || !$this->sections->allows($user, $sectionId)) {
            throw ArticleRefused::forbidden('Vous ne pouvez pas écrire dans cette rubrique.');
        }
        $exists = $this->pdo->prepare('SELECT 1 FROM sections WHERE id = ?');
        $exists->execute([$sectionId]);
        if (!$exists->fetchColumn()) {
            throw ArticleRefused::invalid('Rubrique inconnue.');
        }
        $now = $this->clock->stamp();
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO articles (section_id, status, created_by, created_at, updated_at, lock_user_id, lock_expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$sectionId, Status::BROUILLON, $user->id, $now, $now, $user->id, $this->lockUntil()]);
            $id = (int) $this->pdo->lastInsertId();
            foreach (self::LANGS as $lang) {
                $this->pdo->prepare('INSERT INTO article_translations (article_id, lang, updated_at) VALUES (?, ?, ?)')->execute([$id, $lang, $now]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.creation', 'article', $id, ['section']);

        return $id;
    }

    /**
     * Enregistre une langue (champs présents seulement) et les réglages communs.
     *
     * @param array<string, mixed> $input
     * @return array{saved_at: string, version_id: ?int, rejected: list<string>, changed: list<string>, status: string, slug: string}
     */
    public function save(CurrentUser $user, int $id, string $lang, array $input, bool $autosave, ?string $reason = null): array
    {
        $article = $this->find($id) ?? throw ArticleRefused::invalid('Article introuvable.');
        if (!in_array($lang, self::LANGS, true)) {
            throw ArticleRefused::invalid('Langue inconnue.');
        }
        if (($refusal = $this->editRefusal($user, $article)) !== null) {
            throw ArticleRefused::forbidden($refusal);
        }
        $this->takeLock($user, $article, false);

        $current = $this->translation($id, $lang);
        $next = [];
        foreach (self::TEXT_LIMITS as $field => $max) {
            if (array_key_exists($field, $input)) {
                $next[$field] = mb_substr($this->html->text((string) $input[$field]), 0, $max);
            }
        }
        $rejected = [];
        if (array_key_exists('blocks', $input)) {
            $cleaned = $this->cleaner->clean($input['blocks']);
            $next['blocks'] = $cleaned->json();
            $rejected = $cleaned->rejected;
        }
        $next['slug'] = $this->slugFor($article, $lang, $current, $input, $next['title'] ?? (string) $current['title']);

        $changed = [];
        foreach ($next as $field => $value) {
            if ((string) $value !== (string) ($current[$field] ?? '')) {
                $changed[] = $field;
            }
        }
        $common = $this->commonChanges($user, $article, $input);
        $afterHooks = $changed !== [] || $common !== [] ? array_filter(array_map(fn ($hook) => $hook($id), $this->beforeHooks)) : [];
        $now = $this->clock->stamp();
        $versionId = null;

        $this->pdo->beginTransaction();
        try {
            if ($changed !== []) {
                $row = array_merge($current, $next);
                $sets = [];
                $values = [];
                foreach ($changed as $field) {
                    $sets[] = "$field = ?";
                    $values[] = $next[$field] === '' && $field === 'slug' ? null : $next[$field];
                }
                if (in_array('blocks', $changed, true)) {
                    $sets[] = 'body_text = ?';
                    $values[] = $this->renderer->plainText(Cleaned::decode($row['blocks']));
                }
                // US17 : toute modification d'une langue retire sa marque « relue »
                array_push($sets, 'reviewed_by = NULL', 'reviewed_at = NULL', 'updated_by = ?', 'updated_at = ?', 'written_by = COALESCE(written_by, ?)');
                array_push($values, $user->id, $now, $user->id);
                if ($current['ready_at'] === null && $this->isComplete($row)) {
                    $sets[] = 'ready_at = ?';
                    $values[] = $now;
                }
                $values[] = $current['id'];
                $this->pdo->prepare('UPDATE article_translations SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($values);
                $versionId = $this->version($user, $id, $lang, $row, $autosave, $reason, $changed);
            }
            if ($common !== []) {
                $sets = [];
                foreach (array_keys($common) as $field) {
                    $sets[] = ($field === 'section' ? 'section_id' : $field) . ' = ?';
                }
                $this->pdo->prepare('UPDATE articles SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute([...array_values($common), $id]);
                $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.reglages', 'article', $id, array_keys($common));
            }
            if ($changed !== [] || $common !== []) {
                $this->pdo->prepare('UPDATE articles SET updated_at = ? WHERE id = ?')->execute([$now, $id]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        foreach ($afterHooks as $after) {
            $after();
        }
        $fields = [...array_map(fn ($f) => "$lang.$f", $changed), ...array_keys($common)];
        if ($fields !== []) {
            foreach ($this->listeners as $listener) {
                $listener($this->find($id), $user, $fields);
            }
        }

        return [
            'saved_at' => Time::local($now, 'H:i:s'),
            'version_id' => $versionId,
            'rejected' => $rejected,
            'changed' => $fields,
            'status' => (string) $this->find($id)['status'],
            'slug' => (string) $this->translation($id, $lang)['slug'],
        ];
    }

    /**
     * Pose ou prolonge le verrou d'édition. Renvoie la personne qui le tient si ce n'est pas l'appelant.
     *
     * @return array{name: string, until: string}|null
     */
    public function lock(CurrentUser $user, int $id, bool $force = false): ?array
    {
        $article = $this->find($id) ?? throw ArticleRefused::invalid('Article introuvable.');
        if (!$this->canEdit($user, $article)) {
            throw ArticleRefused::forbidden();
        }
        $holder = $this->holder($user, $article);
        if ($holder !== null && !$force) {
            return $holder;
        }
        $this->takeLock($user, $article, true);
        if ($holder !== null) {
            $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.verrou_repris', 'article', $id);
        }

        return null;
    }

    public function release(CurrentUser $user, int $id): void
    {
        $this->pdo->prepare('UPDATE articles SET lock_user_id = NULL, lock_expires_at = NULL WHERE id = ? AND lock_user_id = ?')->execute([$id, $user->id]);
    }

    /**
     * Autre personne en train d'éditer (verrou non expiré), ou null.
     *
     * @return array{name: string, until: string}|null
     */
    public function holder(CurrentUser $user, array $article): ?array
    {
        if ($article['lock_user_id'] === null || (int) $article['lock_user_id'] === $user->id || (string) $article['lock_expires_at'] <= $this->clock->stamp()) {
            return null;
        }

        return ['name' => (string) $article['lock_user_name'], 'until' => (string) $article['lock_expires_at']];
    }

    /** @return list<array<string, mixed>> */
    public function versions(int $id, ?string $lang = null): array
    {
        $sql = 'SELECT v.id, v.lang, v.reason, v.created_at, v.user_id, u.name AS user_name FROM article_versions v JOIN users u ON u.id = v.user_id WHERE v.article_id = ?'
            . ($lang ? ' AND v.lang = ?' : '') . ' ORDER BY v.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($lang ? [$id, $lang] : [$id]);

        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function versionRow(int $id, int $versionId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM article_versions WHERE id = ? AND article_id = ?');
        $stmt->execute([$versionId, $id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['data'] = json_decode((string) $row['payload'], true) ?: [];

        return $row;
    }

    public function restore(CurrentUser $user, int $id, int $versionId): void
    {
        $version = $this->versionRow($id, $versionId) ?? throw ArticleRefused::invalid('Version introuvable.');
        $data = $version['data'];
        $input = array_intersect_key($data, array_flip(self::CONTENT));
        $input['blocks'] = json_decode((string) ($data['blocks'] ?? ''), true) ?? [];
        $this->save($user, $id, (string) $version['lang'], $input, false, 'Restauration de la version du ' . Time::local($version['created_at']));
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.restauration', 'article', $id, [$version['lang'] . '.version']);
    }

    /**
     * Articles visibles par le compte (liste BO-Articles).
     *
     * @param array{status?: string, section?: int, q?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function listFor(CurrentUser $user, array $filters = [], int $limit = 100): array
    {
        if (!$user->can('editorial.read')) {
            return [];
        }
        $where = ['a.status NOT IN (' . $this->marks(Status::REPRISE) . ')'];
        $params = Status::REPRISE;
        $status = $filters['status'] ?? null;
        if ($status !== null && $status !== '') {
            $where[] = 'a.status = ?';
            $params[] = $status;
        } else {
            $where[] = 'a.status <> ?';
            $params[] = Status::CORBEILLE;
        }
        if (!$this->sections->seesAll($user)) {
            if ($user->sectionIds === []) {
                return [];
            }
            $where[] = 'a.section_id IN (' . $this->marks($user->sectionIds) . ')';
            $params = [...$params, ...$user->sectionIds];
        }
        if (!empty($filters['section'])) {
            $where[] = '(a.section_id = ? OR s.parent_id = ?)';
            array_push($params, (int) $filters['section'], (int) $filters['section']);
        }
        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            $where[] = '(fr.title LIKE ? OR en.title LIKE ?)';
            array_push($params, "%$q%", "%$q%");
        }
        // File de relecture : les articles prioritaires d'abord (US3, scénario 9)
        $order = in_array($status, [Status::PROPOSE, Status::RELECTURE], true) ? 'a.priority DESC, a.proposed_at ASC, a.id ASC' : 'a.updated_at DESC, a.id DESC';
        $stmt = $this->pdo->prepare(
            'SELECT a.*, s.name_fr AS section_name, u.name AS created_by_name, fr.title AS title_fr, en.title AS title_en,
                    fr.reviewed_at AS fr_reviewed_at, en.reviewed_at AS en_reviewed_at
             FROM articles a JOIN sections s ON s.id = a.section_id JOIN users u ON u.id = a.created_by
             LEFT JOIN article_translations fr ON fr.article_id = a.id AND fr.lang = \'fr\'
             LEFT JOIN article_translations en ON en.article_id = a.id AND en.lang = \'en\'
             WHERE ' . implode(' AND ', $where) . " ORDER BY $order LIMIT " . max(1, min($limit, 500))
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** @return array<string, int> nombre d'articles par état, pour les onglets */
    public function countsFor(CurrentUser $user): array
    {
        $counts = array_fill_keys(array_keys(Status::LABELS), 0);
        foreach ($this->listFor($user, ['status' => ''], 500) as $row) {
            $counts[$row['status']]++;
        }
        foreach ($this->listFor($user, ['status' => Status::CORBEILLE], 500) as $row) {
            $counts[Status::CORBEILLE]++;
        }

        return $counts;
    }

    public function isComplete(array $translation): bool
    {
        return trim((string) $translation['title']) !== ''
            && trim((string) ($translation['lede'] ?? '')) !== ''
            && Cleaned::decode($translation['blocks'] ?? null) !== [];
    }

    private function contributorOnly(CurrentUser $user): bool
    {
        return $user->has(Roles::CONTRIBUTEUR) && !$user->has(Roles::JOURNALISTE) && !$user->can('editorial.review');
    }

    private function lockUntil(): string
    {
        return gmdate('Y-m-d H:i:s', strtotime($this->clock->stamp() . ' UTC') + self::LOCK_SECONDS);
    }

    private function takeLock(CurrentUser $user, array $article, bool $force): void
    {
        $holder = $this->holder($user, $article);
        if ($holder !== null && !$force) {
            throw ArticleRefused::conflict(sprintf(
                'Article en cours d’édition par %s (depuis %s). Vos modifications ne sont pas enregistrées : copiez-les puis rechargez la page.',
                $holder['name'],
                Time::local(gmdate('Y-m-d H:i:s', strtotime($holder['until'] . ' UTC') - self::LOCK_SECONDS), 'H:i'),
            ));
        }
        $this->pdo->prepare('UPDATE articles SET lock_user_id = ?, lock_expires_at = ? WHERE id = ?')->execute([$user->id, $this->lockUntil(), $article['id']]);
    }

    /** @param array<string, mixed> $input */
    private function slugFor(array $article, string $lang, array $current, array $input, string $title): string
    {
        $wanted = trim((string) ($input['slug'] ?? ''));
        if ($wanted !== '') {
            $slug = Slug::make($wanted);
        } elseif ($article['first_published_at'] === null) {
            // Avant la première publication, l'adresse suit le titre
            $slug = Slug::make($title);
        } else {
            return (string) $current['slug'];
        }
        if ($slug === '') {
            return $article['first_published_at'] === null ? '' : (string) $current['slug'];
        }
        $base = $slug;
        $stmt = $this->pdo->prepare('SELECT 1 FROM article_translations WHERE lang = ? AND slug = ? AND article_id <> ?');
        for ($n = 2; ; $n++) {
            $stmt->execute([$lang, $slug, $article['id']]);
            if (!$stmt->fetchColumn()) {
                return $slug;
            }
            $slug = $base . '-' . $n;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, int>
     */
    private function commonChanges(CurrentUser $user, array $article, array $input): array
    {
        $changes = [];
        if (isset($input['section_id']) && (int) $input['section_id'] !== (int) $article['section_id']) {
            $target = (int) $input['section_id'];
            if (!$this->sections->allows($user, $target)) {
                throw ArticleRefused::forbidden('Vous ne pouvez pas déplacer l’article dans cette rubrique.');
            }
            $changes['section'] = $target;
        }
        foreach (self::FLAGS as $flag) {
            if (array_key_exists($flag, $input) && (int) (bool) $input[$flag] !== (int) $article[$flag]) {
                // Prioritaire : réglé par la rédaction ; payant et sponsorisé : idem, sans effet avant leur jalon
                $changes[$flag] = (int) (bool) $input[$flag];
            }
        }
        if (array_key_exists('hero_media_id', $input)) {
            $hero = (int) $input['hero_media_id'] ?: null;
            if ($hero !== null) {
                $exists = $this->pdo->prepare("SELECT 1 FROM media WHERE id = ? AND kind = 'image'");
                $exists->execute([$hero]);
                if (!$exists->fetchColumn()) {
                    throw ArticleRefused::invalid('Image principale introuvable dans la médiathèque.');
                }
            }
            if ($hero !== ($article['hero_media_id'] === null ? null : (int) $article['hero_media_id'])) {
                $changes['hero_media_id'] = $hero;
            }
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $changed
     */
    private function version(CurrentUser $user, int $id, string $lang, array $row, bool $autosave, ?string $reason, array $changed): int
    {
        $payload = json_encode(array_intersect_key($row, array_flip(self::CONTENT)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $now = $this->clock->stamp();
        if ($autosave && $reason === null) {
            $last = $this->pdo->prepare('SELECT id, user_id, created_at, reason FROM article_versions WHERE article_id = ? AND lang = ? ORDER BY id DESC LIMIT 1');
            $last->execute([$id, $lang]);
            $prev = $last->fetch();
            if ($prev && (int) $prev['user_id'] === $user->id && $prev['reason'] === 'Brouillon automatique'
                && strtotime($now . ' UTC') - strtotime($prev['created_at'] . ' UTC') < self::VERSION_WINDOW) {
                // Même séance d'écriture : la dernière version suit le brouillon
                $this->pdo->prepare('UPDATE article_versions SET payload = ? WHERE id = ?')->execute([$payload, $prev['id']]);

                return (int) $prev['id'];
            }
        }
        $this->pdo->prepare('INSERT INTO article_versions (article_id, lang, payload, user_id, reason, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $lang, $payload, $user->id, $reason ?? ($autosave ? 'Brouillon automatique' : 'Enregistrement'), $now]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.modification', 'article', $id, array_map(fn ($f) => "$lang.$f", $changed));

        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<mixed> $values */
    private function marks(array $values): string
    {
        return implode(', ', array_fill(0, max(1, count($values)), '?'));
    }
}
