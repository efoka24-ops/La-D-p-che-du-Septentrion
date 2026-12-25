<?php

declare(strict_types=1);

namespace App\Readers\Newsletters;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Jobs\Queue;
use App\Common\Time;
use App\Integrations\Mail\BulkMailer;
use App\Integrations\Mail\BulkMessage;
use App\Public\Listings;
use PDO;

/**
 * Éditions des lettres (T081, T082) : lettre du matin composée par la rédaction et programmée à 7 h,
 * lettres de rubrique automatiques. L'envoi se fait par paquets dans la file de jobs, à débit limité,
 * et reprend sur les lignes non envoyées après un arrêt. Seuls des articles publiés y figurent.
 */
final class Editions
{
    public const JOB = 'lettres.envoyer';
    public const SEND_HOUR = '07:00';
    public const MAX_ARTICLES = 12;
    public const INTRO_MAX = 600;
    public const LABELS = ['brouillon' => 'Brouillon', 'programmee' => 'Programmée', 'envoi' => 'Envoi en cours', 'envoyee' => 'Envoyée', 'annulee' => 'Annulée'];

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private AuditLog $audit,
        private Queue $queue,
        private Listings $listings,
        private Newsletters $newsletters,
        private BulkMailer $mailer,
        private LetterRenderer $renderer,
        private int $perMinute = 60,
    ) {
        $this->perMinute = max(1, $perMinute);
    }

    /**
     * Articles proposés à la lettre du matin : publiés depuis 3 jours, d'origine native.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(): array
    {
        $since = $this->clock->stamp($this->clock->now()->modify('-3 days'));

        return $this->listings->cards('fr', '', "a.first_published_at >= ? AND a.origin = 'natif'", [$since], limit: 60);
    }

    /** @param array<string, mixed> $data */
    public function compose(CurrentUser $user, array $data): int
    {
        $this->authorize($user);
        $fields = $this->fields($data);
        $now = $this->clock->stamp();
        $this->pdo->prepare('INSERT INTO newsletter_editions (list_id, intro_fr, intro_en, article_ids, send_at, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->newsletters->listId(Newsletters::MORNING), $fields['intro_fr'], $fields['intro_en'], $fields['article_ids'], $fields['send_at'], 'brouillon', $user->id, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'lettre.composition', 'lettre', $id, ['intro_fr', 'intro_en', 'article_ids', 'send_at']);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(CurrentUser $user, int $id, array $data): void
    {
        $this->authorize($user);
        $edition = $this->editable($id);
        $fields = $this->fields($data);
        $this->pdo->prepare('UPDATE newsletter_editions SET intro_fr = ?, intro_en = ?, article_ids = ?, send_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$fields['intro_fr'], $fields['intro_en'], $fields['article_ids'], $fields['send_at'], $this->clock->stamp(), $edition['id']]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'lettre.modification', 'lettre', $id, ['intro_fr', 'intro_en', 'article_ids', 'send_at']);
    }

    /** Programmée pour 7 h (heure du Cameroun) du jour choisi. */
    public function schedule(CurrentUser $user, int $id): void
    {
        $this->authorize($user);
        $edition = $this->editable($id);
        if ($edition['send_at'] === null || $edition['send_at'] <= $this->clock->stamp()) {
            throw new NewsletterRefused('L’heure d’envoi (7 h) de ce jour est passée : choisissez un autre jour.');
        }
        if ($this->articleIds($edition) === []) {
            throw new NewsletterRefused('Choisissez au moins un article publié.');
        }
        $this->pdo->prepare("UPDATE newsletter_editions SET status = 'programmee', updated_at = ? WHERE id = ?")->execute([$this->clock->stamp(), $id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'lettre.programmation', 'lettre', $id, ['status']);
    }

    public function cancel(CurrentUser $user, int $id): void
    {
        $this->authorize($user);
        $this->editable($id);
        $this->pdo->prepare("UPDATE newsletter_editions SET status = 'annulee', updated_at = ? WHERE id = ?")->execute([$this->clock->stamp(), $id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'lettre.annulation', 'lettre', $id, ['status']);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT e.*, l.code, l.kind, l.section_id FROM newsletter_editions e JOIN newsletter_lists l ON l.id = e.list_id WHERE e.id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 30): array
    {
        return $this->pdo->query('SELECT e.*, l.code, l.kind FROM newsletter_editions e JOIN newsletter_lists l ON l.id = e.list_id ORDER BY e.id DESC LIMIT ' . max(1, $limit))->fetchAll();
    }

    /** @param array<string, mixed> $edition @return list<int> */
    public function articleIds(array $edition): array
    {
        return array_values(array_map('intval', json_decode((string) $edition['article_ids'], true) ?: []));
    }

    /**
     * Articles d'une édition dans une langue, dans l'ordre choisi ; un article dépublié depuis disparaît.
     *
     * @param array<string, mixed> $edition
     * @return list<array<string, mixed>>
     */
    public function articles(array $edition, string $lang): array
    {
        $ids = $this->articleIds($edition);
        if ($ids === []) {
            return [];
        }
        $cards = $this->listings->cards($lang, '', 'a.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids, limit: count($ids));
        usort($cards, fn ($a, $b) => array_search((int) $a['id'], $ids, true) <=> array_search((int) $b['id'], $ids, true));

        return $cards;
    }

    /** Aperçu d'une édition pour la rédaction. @return array{subject: string, text: string, html: string} */
    public function preview(int $id, string $lang): array
    {
        $edition = $this->find($id) ?? throw new NewsletterRefused('Lettre introuvable.', 404);

        return $this->renderer->render($edition, $lang, $this->articles($edition, $lang), '#');
    }

    // ---------- Envoi (cron et file de jobs) ----------

    /** Tâche du cron : démarre les éditions programmées dont l'heure est venue. */
    public function startDue(): int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM newsletter_editions WHERE status = 'programmee' AND send_at <= ?");
        $stmt->execute([$this->clock->stamp()]);
        $started = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $started += (int) $this->start((int) $id);
        }

        return $started;
    }

    /**
     * Tâche de 7 h : une lettre par rubrique qui a des inscrits confirmés et des articles publiés
     * depuis la veille (d'origine native) ; rien ne part sans nouveauté.
     */
    public function sectionLetters(): int
    {
        $since = $this->clock->stamp($this->clock->now()->modify('-24 hours'));
        $lists = $this->pdo->query("SELECT l.id, l.section_id FROM newsletter_lists l WHERE l.kind = 'rubrique' AND l.active = 1
            AND EXISTS (SELECT 1 FROM newsletter_subscriptions s WHERE s.list_id = l.id AND s.confirmed_at IS NOT NULL)")->fetchAll();
        $started = 0;
        foreach ($lists as $list) {
            $ids = array_column($this->listings->cards('fr', '', "(s.id = ? OR s.parent_id = ?) AND a.first_published_at >= ? AND a.origin = 'natif'", [$list['section_id'], $list['section_id'], $since], limit: self::MAX_ARTICLES), 'id');
            if ($ids === []) {
                continue;
            }
            $now = $this->clock->stamp();
            $this->pdo->prepare("INSERT INTO newsletter_editions (list_id, article_ids, send_at, status, created_at, updated_at) VALUES (?, ?, ?, 'programmee', ?, ?)")
                ->execute([$list['id'], json_encode(array_map('intval', $ids)), $now, $now, $now]);
            $started += (int) $this->start((int) $this->pdo->lastInsertId());
        }

        return $started;
    }

    /** Une ligne d'envoi par inscrit confirmé, dans sa langue, puis le premier paquet est mis en file. */
    public function start(int $id): bool
    {
        $now = $this->clock->stamp();
        $claim = $this->pdo->prepare("UPDATE newsletter_editions SET status = 'envoi', started_at = ?, updated_at = ? WHERE id = ? AND status = 'programmee'");
        $claim->execute([$now, $now, $id]);
        if ($claim->rowCount() !== 1) {
            return false;
        }
        $edition = $this->find($id);
        \assert($edition !== null);
        $this->pdo->prepare("INSERT INTO newsletter_deliveries (edition_id, subscriber_id, lang, status)
            SELECT ?, sub.id, sub.lang, 'a_envoyer' FROM newsletter_subscriptions s JOIN newsletter_subscribers sub ON sub.id = s.subscriber_id
            WHERE s.list_id = ? AND s.confirmed_at IS NOT NULL")->execute([$id, $edition['list_id']]);
        $total = $this->pdo->prepare('SELECT COUNT(*) FROM newsletter_deliveries WHERE edition_id = ?');
        $total->execute([$id]);
        $this->pdo->prepare('UPDATE newsletter_editions SET total = ? WHERE id = ?')->execute([(int) $total->fetchColumn(), $id]);
        $this->queue->push(self::JOB, ['edition_id' => $id]);

        return true;
    }

    /**
     * Un paquet d'au plus « perMinute » messages. Un inscrit désabonné entre-temps n'est pas servi.
     *
     * @return bool true quand l'édition est entièrement envoyée
     */
    public function deliverPacket(int $id): bool
    {
        $edition = $this->find($id);
        if ($edition === null || $edition['status'] !== 'envoi') {
            return true;
        }
        $stmt = $this->pdo->prepare("SELECT d.subscriber_id, d.lang, sub.email, s.confirmed_at FROM newsletter_deliveries d
            LEFT JOIN newsletter_subscribers sub ON sub.id = d.subscriber_id
            LEFT JOIN newsletter_subscriptions s ON s.subscriber_id = d.subscriber_id AND s.list_id = ?
            WHERE d.edition_id = ? AND d.status = 'a_envoyer' ORDER BY d.subscriber_id LIMIT " . $this->perMinute);
        $stmt->execute([$edition['list_id'], $id]);
        $rows = $stmt->fetchAll();
        $articles = [];
        $messages = [];
        $targets = [];
        foreach ($rows as $row) {
            $lang = $row['lang'] === 'en' ? 'en' : 'fr';
            $articles[$lang] ??= $this->articles($edition, $lang);
            if ($row['email'] === null || $row['confirmed_at'] === null || $articles[$lang] === []) {
                $this->mark($id, (int) $row['subscriber_id'], 'annule');
                continue;
            }
            $unsubscribe = $this->newsletters->unsubscribeUrl((int) $row['subscriber_id'], (string) $row['email'], $lang, (string) $edition['code']);
            $letter = $this->renderer->render($edition, $lang, $articles[$lang], $unsubscribe);
            $messages[] = new BulkMessage((string) $row['email'], $letter['subject'], $letter['text'], $letter['html'], [
                'List-Unsubscribe' => "<$unsubscribe>",
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ]);
            $targets[] = (int) $row['subscriber_id'];
        }
        $results = $messages === [] ? [] : $this->mailer->sendBatch($messages);
        foreach ($targets as $i => $subscriber) {
            $error = array_key_exists($i, $results) ? $results[$i] : 'aucune réponse du prestataire'; // null = parti
            $this->mark($id, $subscriber, $error === null ? 'envoye' : 'echec', $error);
        }
        $this->pdo->prepare("UPDATE newsletter_editions SET
            sent = (SELECT COUNT(*) FROM newsletter_deliveries WHERE edition_id = ? AND status = 'envoye'),
            failed = (SELECT COUNT(*) FROM newsletter_deliveries WHERE edition_id = ? AND status = 'echec'),
            updated_at = ? WHERE id = ?")->execute([$id, $id, $this->clock->stamp(), $id]);
        $left = $this->pdo->prepare("SELECT COUNT(*) FROM newsletter_deliveries WHERE edition_id = ? AND status = 'a_envoyer'");
        $left->execute([$id]);
        if ((int) $left->fetchColumn() > 0) {
            return false;
        }
        $this->pdo->prepare("UPDATE newsletter_editions SET status = 'envoyee', finished_at = ? WHERE id = ?")->execute([$this->clock->stamp(), $id]);

        return true;
    }

    /** Envoi suivant dans une minute : débit limité pour le serveur de messagerie de l'hébergement. */
    public function continueLater(int $id): void
    {
        $this->queue->push(self::JOB, ['edition_id' => $id], delay: '+1 minute');
    }

    // ---------- Interne ----------

    private function authorize(CurrentUser $user): void
    {
        if (!$user->can('newsletters.compose')) {
            throw new NewsletterRefused('Seuls le rédacteur en chef et le secrétariat de rédaction composent les lettres.', 403);
        }
    }

    /** @return array<string, mixed> */
    private function editable(int $id): array
    {
        $edition = $this->find($id) ?? throw new NewsletterRefused('Lettre introuvable.', 404);
        if ($edition['kind'] !== 'matin' || !in_array($edition['status'], ['brouillon', 'programmee'], true)) {
            throw new NewsletterRefused('Cette lettre ne peut plus être modifiée.', 409);
        }

        return $edition;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{intro_fr: string, intro_en: string, article_ids: string, send_at: ?string}
     */
    private function fields(array $data): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($data['article_ids'] ?? [])), fn ($i) => $i > 0)));
        if (count($ids) > self::MAX_ARTICLES) {
            throw new NewsletterRefused('Une lettre compte au plus ' . self::MAX_ARTICLES . ' articles.');
        }
        if ($ids !== []) {
            // Jamais un article non publié : chaque article choisi doit être en ligne dans les deux langues
            $published = array_map('intval', array_column($this->listings->cards('fr', '', 'a.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids, limit: count($ids)), 'id'));
            if (array_diff($ids, $published) !== []) {
                throw new NewsletterRefused('Seuls des articles publiés peuvent figurer dans une lettre.');
            }
        }
        $date = (string) ($data['date'] ?? '');
        $sendAt = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? Time::toUtc("$date " . self::SEND_HOUR . ':00') : null;
        if ($sendAt === null) {
            throw new NewsletterRefused('Choisissez le jour d’envoi.');
        }
        if ($sendAt <= $this->clock->stamp()) {
            // Refusé dès l'enregistrement : une lettre programmée ne doit jamais partir sur-le-champ par erreur
            throw new NewsletterRefused('L’heure d’envoi (7 h) de ce jour est passée : choisissez un autre jour.');
        }

        return [
            'intro_fr' => self::plainText((string) ($data['intro_fr'] ?? ''), self::INTRO_MAX),
            'intro_en' => self::plainText((string) ($data['intro_en'] ?? ''), self::INTRO_MAX),
            'article_ids' => (string) json_encode($ids),
            'send_at' => $sendAt,
        ];
    }

    /** Texte brut sur plusieurs lignes : balises et caractères de contrôle retirés, longueur bornée. */
    public static function plainText(string $input, int $max): string
    {
        $text = html_entity_decode(strip_tags($input), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strip_tags(str_replace("\r\n", "\n", $text));
        $text = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $text) ?? '';
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? '';

        return trim(mb_substr($text, 0, $max));
    }

    private function mark(int $edition, int $subscriber, string $status, ?string $error = null): void
    {
        $this->pdo->prepare('UPDATE newsletter_deliveries SET status = ?, error = ?, sent_at = ? WHERE edition_id = ? AND subscriber_id = ?')
            ->execute([$status, $error, $status === 'envoye' ? $this->clock->stamp() : null, $edition, $subscriber]);
    }
}
