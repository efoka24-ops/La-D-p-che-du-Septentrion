<?php

declare(strict_types=1);

namespace App\Readers\Comments;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Time;
use PDO;

/**
 * Commentaires des lecteurs (US10, FR-010, FR-022). Le texte est gardé brut, jamais interprété :
 * Twig l'échappe à l'affichage et aucun lien n'est rendu cliquable. Seuls les lecteurs connectés,
 * e-mail et numéro vérifiés, commentent. Anti-robot : champ piège, jeton daté signé (délai minimal
 * de saisie) et limite par lecteur.
 */
final class Comments
{
    public const MAX = 2000;
    public const REPORT_THRESHOLD = 3;
    public const MIN_SECONDS = 5;
    public const TOKEN_TTL = 86400;
    public const PER_HOUR = 5;
    public const INTERVAL = 30;

    public const PENDING = 'en_attente';
    public const PUBLISHED = 'publie';
    public const REFUSED = 'refuse';
    public const HIDDEN = 'masque';
    public const STATUSES = [self::PENDING, self::HIDDEN, self::PUBLISHED, self::REFUSED];
    public const LABELS = [self::PENDING => 'En attente', self::HIDDEN => 'Masqués (signalés)', self::PUBLISHED => 'Publiés', self::REFUSED => 'Refusés'];

    public const BEFORE = 'avant';
    public const AFTER = 'apres';

    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit, private string $key)
    {
    }

    /** Texte brut : rien n'est retiré ni interprété, seuls les caractères de contrôle et les lignes vides en série disparaissent. */
    public static function clean(string $input): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $input);
        $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $text) ?? '';
        $text = preg_replace("/[ \t]+\n/u", "\n", $text) ?? '';
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? '';

        return trim($text);
    }

    /** Jeton du formulaire : heure d'émission signée, pour imposer un délai minimal de saisie. */
    public function formToken(): string
    {
        $issued = (string) $this->clock->now()->getTimestamp();

        return $issued . '.' . hash_hmac('sha256', 'commentaire|' . $issued, $this->key);
    }

    /**
     * Enregistre un commentaire ; renvoie son statut (en attente ou publié selon le réglage).
     *
     * @param array{body?: mixed, t?: mixed, site?: mixed} $input « site » est le champ piège, invisible pour un humain
     */
    public function post(?int $readerId, int $articleId, string $lang, array $input): string
    {
        $reader = $readerId === null ? null : $this->reader($readerId);
        if ($reader === null) {
            throw new CommentRefused('login', 403);
        }
        if ($reader['email_verified_at'] === null || $reader['phone_verified_at'] === null) {
            throw new CommentRefused('verify', 403);
        }
        if (!$this->isOpen($articleId)) {
            throw new CommentRefused('closed', 409);
        }
        if (trim((string) ($input['site'] ?? '')) !== '' || !$this->tokenIsValid((string) ($input['t'] ?? ''))) {
            throw new CommentRefused('robot');
        }
        $body = self::clean((string) ($input['body'] ?? ''));
        if ($body === '') {
            throw new CommentRefused('empty');
        }
        if (mb_strlen($body) > self::MAX) {
            throw new CommentRefused('too_long');
        }
        $now = $this->clock->now();
        $stmt = $this->pdo->prepare('SELECT COUNT(*) AS n, MAX(created_at) AS last FROM comments WHERE reader_id = ? AND created_at >= ?');
        $stmt->execute([$readerId, $this->clock->stamp($now->modify('-1 hour'))]);
        $recent = $stmt->fetch();
        if ((int) $recent['n'] >= self::PER_HOUR || ($recent['last'] && Clock::parse((string) $recent['last'])->getTimestamp() > $now->getTimestamp() - self::INTERVAL)) {
            throw new CommentRefused('too_fast', 429);
        }
        $status = $this->mode() === self::AFTER ? self::PUBLISHED : self::PENDING;
        $this->pdo->prepare('INSERT INTO comments (article_id, reader_id, lang, body, status, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$articleId, $readerId, $lang === 'en' ? 'en' : 'fr', $body, $status, $this->clock->stamp($now)]);

        return $status;
    }

    /** Signalement par un lecteur connecté, une fois par commentaire ; masque le commentaire au seuil. */
    public function report(?int $readerId, int $commentId, string $reason): void
    {
        if ($readerId === null || $this->reader($readerId) === null) {
            throw new CommentRefused('login', 403);
        }
        $comment = $this->find($commentId);
        if ($comment === null || $comment['status'] !== self::PUBLISHED) {
            throw new CommentRefused('not_found', 404);
        }
        $exists = $this->pdo->prepare('SELECT 1 FROM comment_reports WHERE comment_id = ? AND reader_id = ?');
        $exists->execute([$commentId, $readerId]);
        if ($exists->fetchColumn() === false) {
            $this->pdo->prepare('INSERT INTO comment_reports (comment_id, reader_id, reason, created_at) VALUES (?, ?, ?, ?)')
                ->execute([$commentId, $readerId, mb_substr(self::clean($reason), 0, 255), $this->clock->stamp()]);
        }
        if ($this->reportCount($commentId) - (int) $comment['cleared_reports'] >= self::REPORT_THRESHOLD) {
            $this->pdo->prepare('UPDATE comments SET status = ? WHERE id = ? AND status = ?')->execute([self::HIDDEN, $commentId, self::PUBLISHED]);
        }
    }

    /** Décision d'un modérateur : publier (y compris un commentaire masqué) ou refuser. */
    public function moderate(CurrentUser $user, int $id, string $decision, string $reason = ''): void
    {
        if (!$user->can('comments.moderate')) {
            throw new CommentRefused('forbidden', 403);
        }
        $this->find($id) ?? throw new CommentRefused('not_found', 404);
        $status = $decision === 'publier' ? self::PUBLISHED : self::REFUSED;
        $this->pdo->prepare('UPDATE comments SET status = ?, reason = ?, cleared_reports = ?, moderated_by = ?, moderated_at = ? WHERE id = ?')->execute([
            $status,
            $status === self::REFUSED ? (mb_substr(self::clean($reason), 0, 255) ?: null) : null,
            $this->reportCount($id),
            $user->id,
            $this->clock->stamp(),
            $id,
        ]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, $status === self::PUBLISHED ? 'commentaire.publication' : 'commentaire.refus', 'comment', $id, ['status']);
    }

    /** Ouvre ou ferme les commentaires d'un article (rédacteur en chef, US10 scénario 3). */
    public function setOpen(CurrentUser $user, int $articleId, bool $open): void
    {
        if (!$user->can('editorial.publish')) {
            throw new CommentRefused('forbidden', 403);
        }
        $this->pdo->prepare('UPDATE articles SET comments_open = ? WHERE id = ?')->execute([$open ? 1 : 0, $articleId]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, $open ? 'commentaires.ouverture' : 'commentaires.fermeture', 'article', $articleId, ['comments_open']);
    }

    public function mode(): string
    {
        return $this->pdo->query('SELECT mode FROM comment_settings WHERE id = 1')->fetchColumn() === self::AFTER ? self::AFTER : self::BEFORE;
    }

    /** Modération avant ou après publication (rédacteur en chef). */
    public function setMode(CurrentUser $user, string $mode): void
    {
        if (!$user->can('editorial.publish')) {
            throw new CommentRefused('forbidden', 403);
        }
        $mode = $mode === self::AFTER ? self::AFTER : self::BEFORE;
        $this->pdo->prepare('UPDATE comment_settings SET mode = ?, updated_by = ?, updated_at = ? WHERE id = 1')->execute([$mode, $user->id, $this->clock->stamp()]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'commentaires.reglage', 'comment_settings', 1, ['mode']);
    }

    public function isOpen(int $articleId): bool
    {
        $stmt = $this->pdo->prepare("SELECT comments_open FROM articles WHERE id = ? AND status = 'publie'");
        $stmt->execute([$articleId]);

        return (int) $stmt->fetchColumn() === 1;
    }

    /** @return list<array<string, mixed>> commentaires publiés d'un article, dans une langue, du plus ancien au plus récent */
    public function published(int $articleId, string $lang): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.body, c.created_at, r.name AS reader_name FROM comments c LEFT JOIN readers r ON r.id = c.reader_id
             WHERE c.article_id = ? AND c.lang = ? AND c.status = ? ORDER BY c.created_at, c.id LIMIT 500'
        );
        $stmt->execute([$articleId, $lang === 'en' ? 'en' : 'fr', self::PUBLISHED]);

        return array_map(fn (array $r) => $r + ['created_local' => Time::local($r['created_at'])], $stmt->fetchAll());
    }

    /** @return list<array<string, mixed>> file de modération (articles publiés seulement : rien de non publié n'y figure) */
    public function queue(CurrentUser $user, string $status): array
    {
        if (!$user->can('comments.read') && !$user->can('comments.moderate')) {
            throw new CommentRefused('forbidden', 403);
        }
        $status = in_array($status, self::STATUSES, true) ? $status : self::PENDING;
        $stmt = $this->pdo->prepare(
            "SELECT c.*, r.name AS reader_name, t.title AS article_title, a.comments_open,
                    (SELECT COUNT(*) FROM comment_reports cr WHERE cr.comment_id = c.id) AS reports
             FROM comments c
             JOIN articles a ON a.id = c.article_id
             JOIN article_translations t ON t.article_id = a.id AND t.lang = c.lang
             LEFT JOIN readers r ON r.id = c.reader_id
             WHERE c.status = ? AND a.status IN ('publie', 'depublie')
             ORDER BY c.created_at, c.id LIMIT 200"
        );
        $stmt->execute([$status]);

        return array_map(fn (array $r) => $r + ['created_local' => Time::local($r['created_at'])], $stmt->fetchAll());
    }

    /** @return array<string, int> nombre de commentaires par statut */
    public function counts(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS n FROM comments GROUP BY status')->fetchAll() as $row) {
            $counts[$row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM comments WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    private function tokenIsValid(string $token): bool
    {
        if (!preg_match('/^([0-9]{1,12})\.([a-f0-9]{64})$/', $token, $m)) {
            return false;
        }
        if (!hash_equals(hash_hmac('sha256', 'commentaire|' . $m[1], $this->key), $m[2])) {
            return false;
        }
        $age = $this->clock->now()->getTimestamp() - (int) $m[1];

        return $age >= self::MIN_SECONDS && $age <= self::TOKEN_TTL;
    }

    private function reportCount(int $commentId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM comment_reports WHERE comment_id = ?');
        $stmt->execute([$commentId]);

        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    private function reader(int $id): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM readers WHERE id = ? AND status = 'actif'");
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }
}
