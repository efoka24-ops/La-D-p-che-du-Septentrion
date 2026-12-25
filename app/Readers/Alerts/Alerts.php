<?php

declare(strict_types=1);

namespace App\Readers\Alerts;

use App\Common\Audit\AuditLog;
use App\Common\Clock;
use App\Common\Features;
use App\Common\Jobs\Queue;
use App\Integrations\Push\PushSender;
use App\Integrations\Push\Vapid;
use App\Public\ArticleUrls;
use App\Public\Urls;
use PDO;

/**
 * Alertes par notification web (T083) pour un article ou une brève publiés, quand le rédacteur en chef
 * a coché « Envoyer une notification ». Le navigateur est réveillé sans contenu ; son service worker
 * lit la dernière alerte dans un fichier statique (aucune donnée personnelle, aucun PHP par lecteur).
 */
final class Alerts
{
    public const JOB = 'alertes.envoyer';
    public const PACKET = 200;
    public const LATEST_FILE = 'derniere.json';
    /** Services de notification des navigateurs : on ne contacte jamais une autre adresse (pas de SSRF). */
    private const PUSH_HOSTS = '/^(fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|[a-z0-9-]+\.push\.apple\.com|[a-z0-9.-]+\.notify\.windows\.com)$/';

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private Queue $queue,
        private Features $features,
        private Vapid $vapid,
        private PushSender $sender,
        private ArticleUrls $urls,
        private AuditLog $audit,
        private string $dir,
    ) {
    }

    /** Fonction active : V2 livrée et clés VAPID configurées ; sinon tout reste éteint, proprement. */
    public function enabled(): bool
    {
        return $this->features->enabled(Features::V2) && $this->vapid->configured();
    }

    public static function allowedEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);

        return strlen($endpoint) <= 600 && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['port'])
            && preg_match(self::PUSH_HOSTS, strtolower((string) ($parts['host'] ?? ''))) === 1;
    }

    /** Inscription d'un navigateur ; une deuxième inscription du même navigateur met seulement la langue à jour. */
    public function subscribe(string $endpoint, string $p256dh, string $auth, string $lang, ?int $readerId = null): bool
    {
        if (!$this->enabled() || !self::allowedEndpoint($endpoint)
            || !preg_match('/^[A-Za-z0-9_-]{0,120}$/', $p256dh) || !preg_match('/^[A-Za-z0-9_-]{0,40}$/', $auth)) {
            return false;
        }
        $lang = $lang === 'en' ? 'en' : 'fr';
        $hash = hash('sha256', $endpoint);
        $exists = $this->pdo->prepare('SELECT id FROM push_subscriptions WHERE endpoint_hash = ?');
        $exists->execute([$hash]);
        if ($exists->fetchColumn() !== false) {
            $this->pdo->prepare('UPDATE push_subscriptions SET lang = ?, p256dh = ?, auth = ?, failures = 0 WHERE endpoint_hash = ?')->execute([$lang, $p256dh, $auth, $hash]);

            return true;
        }
        $this->pdo->prepare('INSERT INTO push_subscriptions (endpoint_hash, endpoint, p256dh, auth, lang, reader_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$hash, $endpoint, $p256dh, $auth, $lang, $readerId, $this->clock->stamp()]);

        return true;
    }

    public function unsubscribe(string $endpoint): void
    {
        $this->pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash = ?')->execute([hash('sha256', $endpoint)]);
    }

    /** Article publié avec la case cochée : une alerte, une seule fois. Renvoie l'identifiant de l'alerte. */
    public function forArticle(int $id): ?int
    {
        $stmt = $this->pdo->prepare("SELECT id, notify, notified_at, status FROM articles WHERE id = ?");
        $stmt->execute([$id]);
        $article = $stmt->fetch();
        if (!$this->enabled() || !$article || !(int) $article['notify'] || $article['notified_at'] !== null || $article['status'] !== 'publie') {
            return null;
        }
        $urls = $this->urls->forArticle($id);
        $titles = $this->pdo->prepare('SELECT lang, title FROM article_translations WHERE article_id = ?');
        $titles->execute([$id]);
        $title = array_column($titles->fetchAll(), 'title', 'lang');
        if (!isset($urls["article:$id:fr"], $urls["article:$id:en"])) {
            return null;
        }
        $alert = $this->create('article', $id, (string) ($title['fr'] ?? ''), (string) ($title['en'] ?? ''), $urls["article:$id:fr"], $urls["article:$id:en"]);
        $this->pdo->prepare('UPDATE articles SET notified_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $id]);

        return $alert;
    }

    /** Brève publiée avec la case cochée. */
    public function forBrief(int $id): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id, notify, notified_at, status, text_fr, text_en FROM briefs WHERE id = ?');
        $stmt->execute([$id]);
        $brief = $stmt->fetch();
        if (!$this->enabled() || !$brief || !(int) $brief['notify'] || $brief['notified_at'] !== null || $brief['status'] !== 'publie') {
            return null;
        }
        $short = fn (string $t) => mb_strlen($t) > 120 ? rtrim(mb_substr($t, 0, 119)) . '…' : $t;
        $alert = $this->create('breve', $id, $short((string) $brief['text_fr']), $short((string) $brief['text_en']), Urls::page('fr', 'fil-info'), Urls::page('en', 'fil-info'));
        $this->pdo->prepare('UPDATE briefs SET notified_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $id]);

        return $alert;
    }

    /**
     * Un paquet de 200 navigateurs ; les abonnements expirés (404, 410) sont supprimés.
     *
     * @return bool true quand tous les navigateurs ont été réveillés
     */
    public function sendPacket(int $alertId): bool
    {
        $stmt = $this->pdo->prepare("SELECT * FROM alerts WHERE id = ? AND status = 'envoi'");
        $stmt->execute([$alertId]);
        $alert = $stmt->fetch();
        if (!$alert || !$this->vapid->configured()) {
            return true;
        }
        $subs = $this->pdo->prepare('SELECT id, endpoint FROM push_subscriptions WHERE id > ? ORDER BY id LIMIT ' . self::PACKET);
        $subs->execute([$alert['last_subscription_id']]);
        $rows = $subs->fetchAll();
        $sent = 0;
        $removed = 0;
        $last = (int) $alert['last_subscription_id'];
        foreach ($rows as $row) {
            $last = (int) $row['id'];
            $result = self::allowedEndpoint((string) $row['endpoint']) ? $this->sender->wake((string) $row['endpoint']) : PushSender::GONE;
            if ($result === PushSender::SENT) {
                $sent++;
                $this->pdo->prepare('UPDATE push_subscriptions SET last_success_at = ?, failures = 0 WHERE id = ?')->execute([$this->clock->stamp(), $row['id']]);
            } elseif ($result === PushSender::GONE) {
                $removed++;
                $this->pdo->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([$row['id']]);
            } else {
                $this->pdo->prepare('UPDATE push_subscriptions SET failures = failures + 1 WHERE id = ?')->execute([$row['id']]);
            }
        }
        $done = count($rows) < self::PACKET;
        $this->pdo->prepare('UPDATE alerts SET last_subscription_id = ?, sent = sent + ?, removed = removed + ?, status = ?, finished_at = ? WHERE id = ?')
            ->execute([$last, $sent, $removed, $done ? 'envoyee' : 'envoi', $done ? $this->clock->stamp() : null, $alertId]);

        return $done;
    }

    public function continueSending(int $alertId): void
    {
        $this->queue->push(self::JOB, ['alert_id' => $alertId]);
    }

    private function create(string $kind, int $item, string $titleFr, string $titleEn, string $urlFr, string $urlEn): int
    {
        $now = $this->clock->stamp();
        $this->pdo->prepare('INSERT INTO alerts (kind, item_id, title_fr, title_en, url_fr, url_en, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$kind, $item, $titleFr, $titleEn, $urlFr, $urlEn, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->writeLatest($id, $titleFr, $titleEn, $urlFr, $urlEn);
        $this->audit->record(null, AuditLog::EDITORIAL, 'alerte.envoi', $kind === 'article' ? 'article' : 'breve', $item, ['notified_at']);
        $this->queue->push(self::JOB, ['alert_id' => $id]);

        return $id;
    }

    /** Fichier lu par le service worker à chaque réveil : la dernière alerte, dans les deux langues. */
    private function writeLatest(int $id, string $titleFr, string $titleEn, string $urlFr, string $urlEn): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $json = json_encode([
            'id' => $id,
            'at' => strtotime($this->clock->stamp() . ' UTC'),
            'fr' => ['title' => $titleFr, 'url' => $urlFr],
            'en' => ['title' => $titleEn, 'url' => $urlEn],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp = $this->dir . '/' . self::LATEST_FILE . '.tmp';
        if (@file_put_contents($tmp, (string) $json, LOCK_EX) !== false) {
            @rename($tmp, $this->dir . '/' . self::LATEST_FILE);
        }
    }
}
