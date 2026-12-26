<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Common\Auth\Passwords;
use App\Common\Clock;
use App\Common\Config;
use App\Common\Database\Connection;
use App\Common\Database\Migrator;
use App\Common\Http\Session;
use App\Common\Mail\Mailer;
use App\Integrations\Teeeotp\OtpProvider;
use App\Kernel;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Application complète sur SQLite en mémoire, horloge figée, session en mémoire,
 * SMS et e-mails remplacés par des doublures.
 */
abstract class AppTestCase extends TestCase
{
    public const PASSWORD = 'Mot-de-passe-solide-1';

    protected PDO $pdo;
    protected Clock $clock;
    protected Session $session;
    protected Config $config;
    protected FakeOtp $otp;
    protected FakeMailer $mailer;
    protected Passwords $passwords;
    /** @var array<string, mixed> */
    protected array $overrides = [];
    private ?App $app = null;

    protected function setUp(): void
    {
        $this->pdo = Connection::memory();
        (new Migrator($this->pdo, Kernel::ROOT . '/database/migrations'))->migrate();
        $this->clock = new Clock();
        $this->clock->freeze('2027-01-15 08:00:00');
        $this->session = new Session();
        $this->otp = new FakeOtp();
        $this->mailer = new FakeMailer();
        // Argon2id avec un coût réduit : mêmes règles, tests rapides
        $this->passwords = new Passwords(['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
        $this->config = new Config([
            'APP_ENV' => 'test',
            'APP_URL' => 'https://www.exemple.test',
            'APP_KEY' => str_repeat('ab', 32),
            'DB_DRIVER' => 'sqlite',
            // Les tests historiques gardent le code SMS ; la production s'en passe (décision du 2026-12-26)
            'LOGIN_SMS_CODE' => '1',
        ]);
    }

    /** @param array<string, string> $config */
    protected function configure(array $config): void
    {
        $this->config = $this->config->with($config);
        $this->app = null;
    }

    protected function app(): App
    {
        return $this->app ??= Kernel::create($this->config, [
            PDO::class => $this->pdo,
            Clock::class => $this->clock,
            Session::class => $this->session,
            OtpProvider::class => $this->otp,
            Mailer::class => $this->mailer,
            Passwords::class => $this->passwords,
        ] + $this->overrides);
    }

    /** Service de l'application (après remplacement des doublures). */
    protected function service(string $id): mixed
    {
        $container = $this->app()->getContainer();
        \assert($container !== null);

        return $container->get($id);
    }

    /**
     * @param array<string, string|array<int|string, string>> $form
     * @param array<string, string> $headers
     */
    protected function request(string $method, string $path, array $form = [], array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'https://www.exemple.test' . $path, ['REMOTE_ADDR' => '197.159.0.10']);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($method !== 'GET') {
            $request = $request->withParsedBody($form);
        }

        return $this->app()->handle($request);
    }

    /** POST d'un formulaire avec le jeton anti-CSRF de la session. */
    protected function submit(string $path, array $form = []): ResponseInterface
    {
        return $this->request('POST', $path, $form + ['_csrf' => $this->session->csrfToken()]);
    }

    protected function get(string $path): ResponseInterface
    {
        return $this->request('GET', $path);
    }

    protected function body(ResponseInterface $response): string
    {
        return (string) $response->getBody();
    }

    protected static function assertRedirect(string $to, ResponseInterface $response): void
    {
        self::assertContains($response->getStatusCode(), [302, 303], 'redirection attendue');
        self::assertSame($to, $response->getHeaderLine('Location'));
    }

    /**
     * Crée un compte actif avec ses rôles (sans passer par les règles d'attribution).
     *
     * @param list<string> $roles
     * @param list<int> $sections
     */
    protected function makeUser(array $roles, ?string $email = null, ?string $phone = '+237690000001', array $sections = [], string $status = 'active'): int
    {
        static $n = 0;
        $n++;
        $email ??= "compte$n@exemple.test";
        $now = $this->clock->stamp();
        $stmt = $this->pdo->prepare('INSERT INTO users (name, email, phone, password_hash, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute(["Compte $n", $email, $phone, $this->passwords->hash(self::PASSWORD), $status, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        foreach ($roles as $code) {
            $this->pdo->prepare('INSERT INTO user_roles (user_id, role_id, granted_at) SELECT ?, id, ? FROM roles WHERE code = ?')
                ->execute([$id, $now, $code]);
        }
        foreach ($sections as $section) {
            $this->pdo->prepare('INSERT INTO user_sections (user_id, section_id) VALUES (?, ?)')->execute([$id, $section]);
        }

        return $id;
    }

    protected function makeSection(string $nameFr, string $nameEn): int
    {
        $slug = fn (string $s) => strtolower(preg_replace('/[^a-z]+/i', '-', $s));
        $this->pdo->prepare('INSERT INTO sections (name_fr, name_en, slug_fr, slug_en, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$nameFr, $nameEn, $slug($nameFr), $slug($nameEn), $this->clock->stamp()]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Ouvre directement une session authentifiée (sans formulaire ni code). */
    protected function loginAs(int $userId): void
    {
        $this->session->set('user_id', $userId);
        $this->session->set('last_seen', $this->clock->stamp());
    }

    /** @return list<string> */
    protected function rolesOf(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? ORDER BY r.code');
        $stmt->execute([$userId]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<array<string, mixed>> */
    protected function audit(?string $action = null): array
    {
        $sql = 'SELECT * FROM audit_logs' . ($action ? ' WHERE action = ?' : '') . ' ORDER BY id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($action ? [$action] : []);

        return $stmt->fetchAll();
    }
}
