<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Integrations\Push\PushSender;
use App\Integrations\Push\Vapid;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Sections\Sections;
use App\Readers\Alerts\AlertJob;
use App\Readers\Alerts\Alerts;
use Tests\Support\AppTestCase;
use Tests\Support\FakePushSender;
use Tests\Support\Publishes;

/** T083 (US11, scénario 4) : alertes par notification web, envoyées par le rédacteur en chef seul, masquées avant la V2. */
final class AlertsTest extends AppTestCase
{
    use Publishes;

    private const FCM = 'https://fcm.googleapis.com/fcm/send/abc123';
    private const MOZILLA = 'https://updates.push.services.mozilla.com/wpush/v2/xyz';
    private const BRIEF = ['text_fr' => 'Le pont de Mora est rouvert à la circulation.', 'text_en' => 'The Mora bridge is open to traffic again.', 'source' => 'Préfecture du Mayo-Sava'];

    private FakePushSender $push;
    private string $dir;
    /** @var array{public: string, private: string} */
    private static array $keys;
    private int $section;

    public static function setUpBeforeClass(): void
    {
        self::$keys = Vapid::generate();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->push = new FakePushSender();
        $this->overrides[PushSender::class] = $this->push;
        $this->dir = sys_get_temp_dir() . '/dds-alertes-' . bin2hex(random_bytes(4));
        $this->configure(['FEATURES_V2' => '1', 'VAPID_PUBLIC_KEY' => self::$keys['public'], 'VAPID_PRIVATE_KEY' => self::$keys['private'], 'VAPID_SUBJECT' => 'mailto:redaction@exemple.test', 'ALERTS_DIR' => $this->dir]);
        $rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef'], 'rc0@exemple.test'));
        $this->section = $this->service(Sections::class)->create($rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @param array<string, mixed> $body */
    private function subscribe(array $body): int
    {
        return $this->request('POST', '/alertes/abonnement', $body)->getStatusCode();
    }

    private function runJobs(): void
    {
        $job = new AlertJob($this->service(Alerts::class));
        foreach ($this->pdo->query("SELECT id, payload FROM jobs WHERE handler = 'alertes.envoyer' AND done_at IS NULL")->fetchAll() as $row) {
            $job->handle(json_decode($row['payload'], true));
            $this->pdo->exec('UPDATE jobs SET done_at = reserved_at WHERE id = ' . (int) $row['id']);
        }
    }

    public function testHiddenBeforeV2OrWithoutKeys(): void
    {
        $this->configure(['FEATURES_V2' => '0', 'VAPID_PUBLIC_KEY' => self::$keys['public'], 'VAPID_PRIVATE_KEY' => self::$keys['private']]);
        self::assertSame(404, $this->subscribe(['endpoint' => self::FCM]));
        self::assertStringNotContainsString('alertes.js', $this->body($this->get('/')));

        $this->configure(['FEATURES_V2' => '1', 'VAPID_PUBLIC_KEY' => '', 'VAPID_PRIVATE_KEY' => '']);
        self::assertSame(404, $this->subscribe(['endpoint' => self::FCM]), 'sans clés VAPID : fonction éteinte proprement');
        self::assertStringNotContainsString('data-alertes', $this->body($this->get('/')));

        $this->configure(['FEATURES_V2' => '1', 'VAPID_PUBLIC_KEY' => self::$keys['public'], 'VAPID_PRIVATE_KEY' => self::$keys['private']]);
        $home = $this->body($this->get('/'));
        self::assertStringContainsString('data-alertes="' . self::$keys['public'] . '"', $home);
        self::assertStringContainsString('/assets/js/alertes.js', $home);
        self::assertFileExists(dirname(__DIR__, 2) . '/public/sw.js');
    }

    public function testBrowsersSubscribeOnlyWithAPushServiceEndpoint(): void
    {
        self::assertSame(201, $this->subscribe(['endpoint' => self::FCM, 'keys' => ['p256dh' => 'BAbc_-123', 'auth' => 'xyz'], 'lang' => 'en']));
        self::assertSame(201, $this->subscribe(['endpoint' => self::FCM, 'keys' => ['p256dh' => 'BAbc_-123', 'auth' => 'xyz'], 'lang' => 'fr']), 'même navigateur : mis à jour');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn());
        self::assertSame('fr', $this->pdo->query('SELECT lang FROM push_subscriptions')->fetchColumn());
        foreach (['http://fcm.googleapis.com/fcm/send/x', 'https://127.0.0.1/hook', 'https://exemple.test/push', 'https://fcm.googleapis.com.evil.test/x', 'https://user@fcm.googleapis.com/x'] as $bad) {
            self::assertSame(422, $this->subscribe(['endpoint' => $bad]), "refusé : $bad (le serveur n'appelle que les services de notification)");
        }
        self::assertSame(204, $this->request('POST', '/alertes/retrait', ['endpoint' => self::FCM])->getStatusCode());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM push_subscriptions')->fetchColumn());
    }

    public function testOnlyTheEditorInChiefTicksTheBoxAndTheAlertLeavesOnceAfterPublication(): void
    {
        $this->subscribe(['endpoint' => self::FCM, 'lang' => 'fr']);
        $this->subscribe(['endpoint' => self::MOZILLA, 'lang' => 'en']);
        $this->push->responses[self::MOZILLA] = PushSender::GONE;

        $journaliste = $this->service(Users::class)->current($this->makeUser(['journaliste'], 'j@exemple.test', sections: [$this->section]));
        $draft = $this->service(Articles::class)->create($journaliste, $this->section);
        $this->loginAs($journaliste->id);
        self::assertStringNotContainsString('Envoyer une notification', $this->body($this->get("/redaction/articles/$draft")));
        $this->submit("/redaction/articles/$draft/enregistrer", ['lang' => 'fr', 'autosave' => '0', 'notify' => '1']);
        self::assertSame(0, (int) $this->pdo->query("SELECT notify FROM articles WHERE id = $draft")->fetchColumn(), 'case ignorée pour un journaliste');

        $rc = $this->makeUser(['redacteur_en_chef'], 'rc@exemple.test');
        $this->loginAs($rc);
        self::assertStringContainsString('Envoyer une notification', $this->body($this->get("/redaction/articles/$draft")));

        // Publication sans la case : pas d'alerte
        $this->publishedIn($this->section, 'Sans alerte', 'No alert');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM alerts')->fetchColumn());

        // Case cochée par le rédacteur en chef après publication : l'alerte part une fois
        $id = $this->publishedIn($this->section, 'Le pont de Mora rouvre', 'Mora bridge reopens');
        $this->submit("/redaction/articles/$id/enregistrer", ['lang' => 'fr', 'autosave' => '0', 'notify' => '1']);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM alerts WHERE kind = 'article' AND item_id = $id")->fetchColumn());
        $this->runJobs();
        self::assertSame([self::FCM, self::MOZILLA], $this->push->woken, 'chaque navigateur est réveillé');
        self::assertSame([self::FCM], $this->pdo->query('SELECT endpoint FROM push_subscriptions')->fetchAll(\PDO::FETCH_COLUMN), 'abonnement expiré supprimé');

        $latest = json_decode((string) file_get_contents($this->dir . '/derniere.json'), true);
        self::assertSame('Le pont de Mora rouvre', $latest['fr']['title']);
        self::assertSame('Mora bridge reopens', $latest['en']['title']);
        self::assertStringStartsWith('/economie/', $latest['fr']['url']);
        self::assertStringStartsWith('/en/economy/', $latest['en']['url']);

        // Jamais deux alertes pour le même article
        $this->submit("/redaction/articles/$id/enregistrer", ['lang' => 'fr', 'autosave' => '0', 'notify' => '0']);
        $this->submit("/redaction/articles/$id/enregistrer", ['lang' => 'fr', 'autosave' => '0', 'notify' => '1']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM alerts')->fetchColumn());
    }

    public function testTickedArticleSendsItsAlertWhenPublished(): void
    {
        $this->subscribe(['endpoint' => self::FCM, 'lang' => 'fr']);
        $users = $this->service(Users::class);
        $journaliste = $users->current($this->makeUser(['journaliste'], 'j2@exemple.test', sections: [$this->section]));
        $sr = $users->current($this->makeUser(['secretaire_redaction'], 'sr2@exemple.test'));
        $rc = $users->current($this->makeUser(['redacteur_en_chef'], 'rc2@exemple.test'));
        $articles = $this->service(Articles::class);
        $workflow = $this->service(\App\Newsroom\Workflow::class);
        $id = $articles->create($journaliste, $this->section);
        foreach (['fr' => 'Crue du Logone', 'en' => 'Logone river floods'] as $lang => $title) {
            $articles->save($journaliste, $id, $lang, ['title' => $title, 'lede' => 'Chapeau', 'blocks' => ['blocks' => [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Texte']]]]], false);
        }
        $articles->release($journaliste, $id);
        $workflow->propose($journaliste, $id);
        $workflow->startReview($sr, $id);
        $workflow->markReviewed($sr, $id, 'fr');
        $workflow->markReviewed($sr, $id, 'en');
        $this->pdo->exec("UPDATE articles SET notify = 1 WHERE id = $id"); // case cochée par le rédacteur en chef dans l'éditeur
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM alerts')->fetchColumn(), 'rien avant la publication');

        $workflow->validateAndPublish($rc, $id);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM alerts WHERE item_id = $id")->fetchColumn(), 'alerte à la publication');
        self::assertNotNull($this->pdo->query("SELECT notified_at FROM articles WHERE id = $id")->fetchColumn());
        $this->runJobs();
        self::assertSame([self::FCM], $this->push->woken);
        self::assertSame('article', $this->audit('alerte.envoi')[0]['entity_type']);
    }

    public function testBriefAlertOnlyFromTheEditorInChief(): void
    {
        $this->subscribe(['endpoint' => self::FCM, 'lang' => 'fr']);
        $sr = $this->makeUser(['secretaire_redaction'], 'sr@exemple.test');
        $this->loginAs($sr);
        self::assertStringNotContainsString('Envoyer une notification', $this->body($this->get('/redaction/fil-info')));
        $this->submit('/redaction/fil-info', ['action' => 'publier', 'notify' => '1'] + self::BRIEF);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM alerts')->fetchColumn(), 'case ignorée pour le secrétariat');

        $this->loginAs($this->makeUser(['redacteur_en_chef'], 'rc3@exemple.test'));
        self::assertStringContainsString('Envoyer une notification', $this->body($this->get('/redaction/fil-info')));
        $this->submit('/redaction/fil-info', ['action' => 'publier', 'notify' => '1'] + self::BRIEF);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM alerts WHERE kind = 'breve'")->fetchColumn());
        $this->runJobs();
        self::assertSame([self::FCM], $this->push->woken);
        $latest = json_decode((string) file_get_contents($this->dir . '/derniere.json'), true);
        self::assertSame(['Le pont de Mora est rouvert à la circulation.', '/fil-info'], [$latest['fr']['title'], $latest['fr']['url']]);
        self::assertSame('/en/news-wire', $latest['en']['url']);
    }

    public function testVapidTokenIsAValidEs256Signature(): void
    {
        $vapid = new Vapid(self::$keys['public'], self::$keys['private'], 'mailto:redaction@exemple.test');
        $header = $vapid->authorization(self::FCM, 1800000000);
        self::assertSame(1, preg_match('/^vapid t=([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+), k=' . preg_quote(self::$keys['public'], '/') . '$/', $header, $m));
        $claims = json_decode((string) base64_decode(strtr($m[2], '-_', '+/')), true);
        self::assertSame(['aud' => 'https://fcm.googleapis.com', 'exp' => 1800000000 + 43200, 'sub' => 'mailto:redaction@exemple.test'], $claims);

        // r||s (64 octets) remis en DER pour vérification par OpenSSL avec la clé publique
        $raw = (string) base64_decode(strtr($m[3], '-_', '+/') . str_repeat('=', (4 - strlen($m[3]) % 4) % 4));
        self::assertSame(64, strlen($raw));
        $int = function (string $b): string {
            $b = ltrim($b, "\0");
            if (ord($b[0]) & 0x80) {
                $b = "\0" . $b;
            }

            return "\x02" . chr(strlen($b)) . $b;
        };
        $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
        $der = "\x30" . chr(strlen($seq)) . $seq;
        $public = openssl_pkey_get_details(openssl_pkey_get_private((string) base64_decode(self::$keys['private'])))['key'];
        self::assertSame(1, openssl_verify("$m[1].$m[2]", $der, $public, OPENSSL_ALGO_SHA256));
        self::assertSame(65, strlen((string) base64_decode(strtr(self::$keys['public'], '-_', '+/') . '===')), 'point P-256 non compressé');
    }
}
