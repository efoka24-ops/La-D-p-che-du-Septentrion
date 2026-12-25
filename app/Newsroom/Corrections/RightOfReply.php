<?php

declare(strict_types=1);

namespace App\Newsroom\Corrections;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Mail\Mailer;
use App\Common\Time;
use App\Newsroom\Articles\ArticleRefused;
use PDO;

/**
 * Registre des droits de réponse (US9 scénarios 2 et 3, FR-009, FR-022, constitution II).
 * Le texte reçu est gardé en texte brut (aucune balise, liens laissés en texte), 5 000 caractères au plus.
 * Le rédacteur en chef et le directeur de la publication traitent le registre (droit replies.manage) ;
 * l'échéance est suivie et un rappel part la veille.
 */
final class RightOfReply
{
    public const MAX = 5000;
    public const NAME_MAX = 120;
    public const CHANNELS = ['formulaire' => 'Formulaire du site', 'courrier' => 'Courrier', 'email' => 'E-mail', 'autre' => 'Autre'];
    public const LABELS = ['recu' => 'Reçu', 'en_examen' => 'En examen', 'publie' => 'Publié', 'refuse' => 'Refusé'];
    private const OPEN = ['recu', 'en_examen'];
    private const REMIND_BEFORE = '+24 hours';

    /** @var list<callable(int): void> */
    private array $listeners = [];

    /**
     * @param int $delayDays délai de traitement, réglage REPLY_DELAY_DAYS (à confirmer par le juriste, T005)
     */
    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private AuditLog $audit,
        private Mailer $mailer,
        private string $appUrl,
        private int $delayDays = 3,
    ) {
        $this->appUrl = rtrim($appUrl, '/');
        $this->delayDays = max(1, $delayDays);
    }

    /** Une réponse a été publiée sous un article : le cache de sa page s'y abonne. */
    public function onChange(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * Demande reçue par le formulaire public (V2).
     *
     * @param array<string, mixed> $input name, email, phone, article_url, body, consent
     */
    public function receive(array $input, string $lang): int
    {
        if (($input['consent'] ?? '') !== '1') {
            throw ArticleRefused::invalid($lang === 'en' ? 'Please accept that we process your request.' : 'Acceptez le traitement de votre demande.');
        }
        $email = trim((string) ($input['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            throw ArticleRefused::invalid($lang === 'en' ? 'Enter a valid e-mail address.' : 'Indiquez une adresse e-mail valide.');
        }
        $url = self::line((string) ($input['article_url'] ?? ''), 500);

        return $this->store(null, $input + ['email' => $email], 'formulaire', $this->articleFromUrl($url), $url, $lang === 'en' ? 'en' : 'fr');
    }

    /**
     * Demande reçue par courrier ou e-mail, saisie dans le back-office.
     *
     * @param array<string, mixed> $input name, email, phone, article_id, body, channel
     */
    public function register(CurrentUser $user, array $input): int
    {
        $this->requireManager($user);
        $channel = (string) ($input['channel'] ?? 'courrier');
        $article = (int) ($input['article_id'] ?? 0);
        if ($article > 0 && !$this->articleExists($article)) {
            throw ArticleRefused::invalid('Article introuvable.');
        }
        $email = trim((string) ($input['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ArticleRefused::invalid('Adresse e-mail invalide.');
        }

        return $this->store($user, $input + ['email' => $email], isset(self::CHANNELS[$channel]) ? $channel : 'autre', $article ?: null, '', 'fr');
    }

    public function examine(CurrentUser $user, int $id): void
    {
        $this->move($user, $id, 'en_examen', ['status'], 'droit_reponse.examen');
    }

    /** Publie la réponse sous l'article visé, telle que reçue. */
    public function publish(CurrentUser $user, int $id): void
    {
        $reply = $this->load($id);
        if ($reply['article_id'] === null) {
            throw ArticleRefused::conflict('Rattachez d’abord la demande à l’article visé.');
        }
        $stmt = $this->pdo->prepare('SELECT status FROM articles WHERE id = ?');
        $stmt->execute([(int) $reply['article_id']]);
        if ($stmt->fetchColumn() !== 'publie') {
            throw ArticleRefused::conflict('L’article visé n’est pas en ligne : la réponse ne peut pas paraître sous lui.');
        }
        $this->move($user, $id, 'publie', ['status', 'published_at'], 'droit_reponse.publication', ['published_at' => $this->clock->stamp()]);
        foreach ($this->listeners as $listener) {
            $listener((int) $reply['article_id']);
        }
    }

    public function refuse(CurrentUser $user, int $id, string $reason): void
    {
        $reason = self::line($reason, 500);
        if (mb_strlen($reason) < 5) {
            throw ArticleRefused::invalid('Indiquez le motif du refus.');
        }
        $this->move($user, $id, 'refuse', ['status', 'decision_reason'], 'droit_reponse.refus', ['decision_reason' => $reason]);
    }

    public function link(CurrentUser $user, int $id, int $articleId): void
    {
        $this->requireManager($user);
        $this->load($id);
        if (!$this->articleExists($articleId)) {
            throw ArticleRefused::invalid('Article introuvable.');
        }
        $this->pdo->prepare('UPDATE right_of_reply SET article_id = ?, updated_at = ? WHERE id = ?')->execute([$articleId, $this->clock->stamp(), $id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'droit_reponse.rattachement', 'right_of_reply', $id, ['article_id']);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM right_of_reply WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row ? $this->decorate($row) : null;
    }

    /** @return list<array<string, mixed>> demandes ouvertes d'abord, par échéance */
    public function all(): array
    {
        $rows = $this->pdo->query(
            "SELECT r.*, t.title AS article_title FROM right_of_reply r
             LEFT JOIN article_translations t ON t.article_id = r.article_id AND t.lang = 'fr'
             ORDER BY CASE WHEN r.status IN ('recu', 'en_examen') THEN 0 ELSE 1 END, r.due_at, r.id"
        )->fetchAll();

        return array_map(fn ($r) => $this->decorate($r), $rows);
    }

    /** @return list<array{name: string, body: string, received: string, published: string}> réponses publiées sous un article */
    public function forArticle(int $articleId): array
    {
        $stmt = $this->pdo->prepare("SELECT requester_name, body, received_at, published_at FROM right_of_reply WHERE article_id = ? AND status = 'publie' ORDER BY published_at, id");
        $stmt->execute([$articleId]);

        return array_map(fn ($r) => [
            'name' => (string) $r['requester_name'],
            'body' => (string) $r['body'],
            'received' => Time::local($r['received_at'], 'd/m/Y'),
            'published' => Time::local($r['published_at'], 'd/m/Y'),
        ], $stmt->fetchAll());
    }

    /** Cron : rappel au rédacteur en chef et au directeur de la publication la veille de l'échéance, une fois. */
    public function remindDue(): int
    {
        $limit = $this->clock->now()->modify(self::REMIND_BEFORE)->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare("SELECT * FROM right_of_reply WHERE status IN ('recu', 'en_examen') AND reminded_at IS NULL AND due_at <= ?");
        $stmt->execute([$limit]);
        $count = 0;
        foreach ($stmt->fetchAll() as $row) {
            $this->notify(
                'Droit de réponse : échéance le ' . Time::local($row['due_at']),
                "Une demande de droit de réponse reçue le " . Time::local($row['received_at']) . " arrive à échéance le " . Time::local($row['due_at']) . ".\n"
                . "Traitez-la dans le registre : {$this->appUrl}/redaction/droits-de-reponse/{$row['id']}\n"
            );
            $this->pdo->prepare('UPDATE right_of_reply SET reminded_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $row['id']]);
            $count++;
        }

        return $count;
    }

    /** Texte brut sur plusieurs lignes : balises et caractères de contrôle retirés, retours à la ligne gardés. */
    public static function plainText(string $input): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $input);
        $text = strip_tags(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $text) ?? '';
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? '';
        $text = preg_replace('/ *\n */u', "\n", $text) ?? '';
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? '';

        return trim($text);
    }

    /** Texte brut d'une ligne, longueur bornée. */
    public static function line(string $input, int $max): string
    {
        $text = strip_tags(html_entity_decode(strip_tags($input), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, $max);
    }

    /** @param array<string, mixed> $input */
    private function store(?CurrentUser $user, array $input, string $channel, ?int $articleId, string $url, string $lang): int
    {
        $en = $lang === 'en';
        $name = self::line((string) ($input['name'] ?? ''), self::NAME_MAX);
        if ($name === '') {
            throw ArticleRefused::invalid($en ? 'Enter your name or your organisation’s name.' : 'Indiquez votre nom ou celui de votre organisation.');
        }
        $body = self::plainText((string) ($input['body'] ?? ''));
        if ($body === '') {
            throw ArticleRefused::invalid($en ? 'Write your reply.' : 'Rédigez votre réponse.');
        }
        if (mb_strlen($body) > self::MAX) {
            throw ArticleRefused::invalid($en ? 'Your reply may not exceed 5,000 characters.' : 'Votre réponse fait 5 000 caractères au plus.');
        }
        $phone = preg_replace('/[^0-9+]/', '', (string) ($input['phone'] ?? '')) ?? '';
        $now = $this->clock->now();
        $stamp = $this->clock->stamp($now);
        $due = $this->clock->stamp($now->modify('+' . $this->delayDays . ' days'));
        $this->pdo->prepare(
            'INSERT INTO right_of_reply (article_id, article_url, requester_name, requester_email, requester_phone, lang, channel, body, received_at, due_at, status, created_by, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$articleId, $url, $name, (string) $input['email'], mb_substr($phone, 0, 32), $lang, $channel, $body, $stamp, $due, 'recu', $user?->id, $stamp]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user?->id, AuditLog::EDITORIAL, 'droit_reponse.reception', 'right_of_reply', $id, ['requester_name', 'body', 'channel']);
        $this->notify(
            'Droit de réponse reçu',
            'Une demande de droit de réponse a été enregistrée le ' . Time::local($stamp) . ' (' . self::CHANNELS[$channel] . ').' . "\n"
            . 'Échéance de traitement : ' . Time::local($due) . "\n"
            . "Registre : {$this->appUrl}/redaction/droits-de-reponse/$id\n"
        );

        return $id;
    }

    /**
     * @param list<string> $fields
     * @param array<string, string> $extra
     */
    private function move(CurrentUser $user, int $id, string $to, array $fields, string $action, array $extra = []): void
    {
        $this->requireManager($user);
        $reply = $this->load($id);
        if (!in_array($reply['status'], self::OPEN, true)) {
            throw ArticleRefused::conflict('Cette demande est déjà traitée.');
        }
        if ($to === 'en_examen' && $reply['status'] === 'en_examen') {
            return;
        }
        $sets = ['status = ?', 'handled_by = ?', 'updated_at = ?'];
        $values = [$to, $user->id, $this->clock->stamp()];
        foreach ($extra as $column => $value) {
            $sets[] = "$column = ?";
            $values[] = $value;
        }
        $this->pdo->prepare('UPDATE right_of_reply SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute([...$values, $id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, $action, 'right_of_reply', $id, $fields);
    }

    private function requireManager(CurrentUser $user): void
    {
        if (!$user->can('replies.manage')) {
            throw ArticleRefused::forbidden('Le registre des droits de réponse est tenu par le rédacteur en chef et le directeur de la publication.');
        }
    }

    /** @return array<string, mixed> */
    private function load(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM right_of_reply WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: throw ArticleRefused::invalid('Demande introuvable.');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decorate(array $row): array
    {
        $open = in_array($row['status'], self::OPEN, true);
        $left = (strtotime($row['due_at'] . ' UTC') - $this->clock->now()->getTimestamp()) / 3600;

        return $row + [
            'status_label' => self::LABELS[$row['status']] ?? $row['status'],
            'channel_label' => self::CHANNELS[$row['channel']] ?? $row['channel'],
            'received_local' => Time::local($row['received_at']),
            'due_local' => Time::local($row['due_at']),
            'open' => $open,
            'late' => $open && $left < 0,
            'soon' => $open && $left >= 0 && $left <= 24,
        ];
    }

    /** Retrouve l'article publié depuis l'adresse donnée par le demandeur (dernier segment = slug). */
    private function articleFromUrl(string $url): ?int
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $segments = array_values(array_filter(explode('/', $path)));
        if ($segments === []) {
            return null;
        }
        $lang = $segments[0] === 'en' ? 'en' : 'fr';
        $slug = (string) end($segments);
        if (!preg_match('/^[a-z0-9-]{1,190}$/', $slug)) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT a.id FROM article_translations t JOIN articles a ON a.id = t.article_id WHERE t.lang = ? AND t.slug = ? AND a.status IN ('publie', 'depublie')");
        $stmt->execute([$lang, $slug]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function articleExists(int $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM articles WHERE id = ?');
        $stmt->execute([$id]);

        return (bool) $stmt->fetchColumn();
    }

    /** Prévient le rédacteur en chef et le directeur de la publication, sans recopier le texte de la demande. */
    private function notify(string $subject, string $body): void
    {
        $stmt = $this->pdo->query(
            "SELECT DISTINCT u.email FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
             WHERE r.code IN ('redacteur_en_chef', 'directeur_publication') AND u.status = 'active' AND u.email <> '' ORDER BY u.email"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            $this->mailer->send((string) $email, $subject, $body);
        }
    }
}
