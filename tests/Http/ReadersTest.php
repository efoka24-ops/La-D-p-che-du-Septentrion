<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Readers\Accounts\Readers;
use Tests\Support\AppTestCase;

/** T073 (phase 15, FR-022) : comptes lecteurs, séparés du back-office, masqués avant la V2. */
final class ReadersTest extends AppTestCase
{
    private const PHONE = '+237699001122';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure(['FEATURES_V2' => '1']);
    }

    /** @param array<string, string> $over */
    private function signup(array $over = [], string $path = '/compte/inscription'): \Psr\Http\Message\ResponseInterface
    {
        return $this->submit($path, $over + [
            'name' => 'Awa Bello',
            'email' => 'awa@exemple.test',
            'phone' => '699 00 11 22',
            'password' => self::PASSWORD,
            'password_confirm' => self::PASSWORD,
            'consent' => '1',
        ]);
    }

    /** @return array<string, mixed> */
    private function reader(string $email = 'awa@exemple.test'): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM readers WHERE email = ?');
        $stmt->execute([$email]);

        return $stmt->fetch() ?: [];
    }

    private function emailLink(): string
    {
        $body = $this->mailer->messages[array_key_last($this->mailer->messages)]['body'];
        self::assertSame(1, preg_match('#https://www\.exemple\.test(/(?:en/account|compte)/[a-z-]+/[a-f0-9]{64})#', $body, $m), 'lien absolu dans l’e-mail');

        return $m[1];
    }

    // Jalon : rien n'existe avant la V2

    public function testAccountPagesAreHiddenBeforeV2(): void
    {
        $this->configure(['FEATURES_V2' => '0']);
        foreach (['/compte', '/compte/inscription', '/compte/connexion', '/en/account', '/en/account/sign-up'] as $path) {
            self::assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
        self::assertStringNotContainsString('/compte', $this->body($this->get('/')), 'pas de lien « Mon compte » avant la V2');
    }

    public function testAccountPagesExistInBothLanguagesWithV2(): void
    {
        $fr = $this->get('/compte/inscription');
        self::assertSame(200, $fr->getStatusCode());
        self::assertStringContainsString('no-store', $fr->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('noindex', $fr->getHeaderLine('X-Robots-Tag'));
        self::assertStringContainsString('Créer un compte', $this->body($fr));
        $en = $this->get('/en/account/sign-up');
        self::assertSame(200, $en->getStatusCode());
        self::assertStringContainsString('Create an account', $this->body($en));
        self::assertStringContainsString('href="/compte"', $this->body($this->get('/')), 'lien « Mon compte » dans l’en-tête');
        self::assertRedirect('/compte/connexion', $this->get('/compte'));
        self::assertRedirect('/en/account/sign-in', $this->get('/en/account'));
    }

    // Inscription, vérification de l'e-mail et du numéro

    public function testSignupSendsEmailLinkAndSmsCodeThenVerifiesBoth(): void
    {
        self::assertRedirect('/compte/verification', $this->signup());
        $row = $this->reader();
        self::assertSame(self::PHONE, $row['phone'], 'numéro normalisé au format +237');
        self::assertSame('fr', $row['lang']);
        self::assertNotSame(self::PASSWORD, $row['password_hash']);
        self::assertNotNull($row['consent_at']);
        self::assertNull($row['email_verified_at']);
        self::assertNull($row['phone_verified_at']);
        self::assertSame((int) $row['id'], $this->session->get('reader_id'), 'connecté après l’inscription');
        self::assertNull($this->session->get('user_id'), 'aucune session du back-office');

        self::assertCount(1, $this->otp->sent);
        self::assertSame(self::PHONE, $this->otp->sent[0]['phone']);
        self::assertCount(1, $this->mailer->messages);
        self::assertSame('awa@exemple.test', $this->mailer->messages[0]['to']);
        self::assertStringContainsString('Confirmez', $this->mailer->messages[0]['subject']);

        // Mauvais code, puis le bon
        $this->submit('/compte/verification', ['code' => '000000']);
        self::assertNull($this->reader()['phone_verified_at']);
        $this->submit('/compte/verification', ['code' => $this->otp->lastCode()]);
        self::assertNotNull($this->reader()['phone_verified_at']);

        $link = $this->emailLink();
        self::assertStringStartsWith('/compte/email/', $link);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM reader_tokens WHERE token_hash = '" . hash('sha256', basename($link)) . "'")->fetchColumn(), 'seule l’empreinte du jeton est gardée');
        $this->get($link);
        self::assertNotNull($this->reader()['email_verified_at']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM reader_tokens WHERE used_at IS NOT NULL')->fetchColumn(), 'lien à usage unique');

        $space = $this->body($this->get('/compte'));
        self::assertStringContainsString('Awa Bello', $space);
        self::assertStringContainsString('vérifié', $space);
    }

    public function testEmailLinkExpiresAfterFortyEightHours(): void
    {
        $this->signup();
        $link = $this->emailLink();
        $this->clock->advance('+49 hours');
        $this->get($link);
        self::assertNull($this->reader()['email_verified_at']);
    }

    public function testSmsCodeAllowsThreeAttemptsAndLimitsResends(): void
    {
        $this->signup();
        $code = $this->otp->lastCode();
        foreach (range(1, 3) as $n) {
            $this->submit('/compte/verification', ['code' => '000000']);
        }
        $this->submit('/compte/verification', ['code' => $code]);
        self::assertNull($this->reader()['phone_verified_at'], 'trois essais au plus par code');

        $this->submit('/compte/verification/renvoyer');
        $this->submit('/compte/verification/renvoyer');
        $this->submit('/compte/verification/renvoyer');
        self::assertCount(3, $this->otp->sent, '3 SMS au plus par heure');
        $this->clock->advance('+61 minutes');
        $this->submit('/compte/verification/renvoyer');
        self::assertCount(4, $this->otp->sent);
        $this->submit('/compte/verification', ['code' => $this->otp->lastCode()]);
        self::assertNotNull($this->reader()['phone_verified_at']);
    }

    public function testOneEmailAndOnePhonePerAccount(): void
    {
        $this->signup();
        $this->session->remove('reader_id');
        $this->signup(['email' => 'autre@exemple.test']);
        $this->signup(['email' => 'AWA@exemple.test', 'phone' => '677 00 00 00']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM readers')->fetchColumn());
        $body = $this->body($this->signup(['email' => 'autre@exemple.test']));
        self::assertStringContainsString('Ce numéro est déjà utilisé', $body);
        self::assertStringContainsString('autre@exemple.test', $body, 'la saisie est gardée');
    }

    public function testInputIsCleanedToPlainTextAndBounded(): void
    {
        $this->signup(['name' => "  <script>alert(1)</script>Awa\x07 <b>Bello</b>   " . str_repeat('x', 200)]);
        $name = (string) $this->reader()['name'];
        self::assertStringNotContainsString('<', $name);
        self::assertStringNotContainsString("\x07", $name);
        self::assertStringStartsWith('alert(1)Awa Bello', $name);
        self::assertLessThanOrEqual(Readers::NAME_MAX, mb_strlen($name));

        $this->session->remove('reader_id');
        foreach ([
            ['email' => 'pas-un-email', 'phone' => '677 11 11 11'],
            ['email' => 'b@exemple.test', 'phone' => '12'],
            ['email' => 'c@exemple.test', 'phone' => '+33 6 12 34 56 78'],
            ['email' => 'd@exemple.test', 'phone' => '677 22 22 22', 'password' => 'court', 'password_confirm' => 'court'],
            ['email' => 'e@exemple.test', 'phone' => '677 33 33 33', 'consent' => ''],
            ['email' => 'f@exemple.test', 'phone' => '677 44 44 44', 'name' => '<b></b>'],
        ] as $bad) {
            $this->signup($bad);
        }
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM readers')->fetchColumn(), 'saisies invalides refusées');

        // Échappement à l'affichage
        $this->session->remove('reader_id');
        $this->submit('/compte/connexion', ['email' => 'awa@exemple.test', 'password' => self::PASSWORD]);
        $this->submit('/compte/profil', ['name' => '<img src=x onerror=alert(1)>Awa', 'lang' => 'fr']);
        self::assertSame('Awa', $this->reader()['name']);
    }

    // Connexion, déconnexion, verrouillage

    public function testLoginLogoutAndLockAfterFiveFailures(): void
    {
        $this->signup();
        $this->submit('/compte/deconnexion');
        self::assertNull($this->session->get('reader_id'));
        self::assertRedirect('/compte/connexion', $this->get('/compte'));

        self::assertRedirect('/compte', $this->submit('/compte/connexion', ['email' => 'Awa@Exemple.test ', 'password' => self::PASSWORD]));
        self::assertIsInt($this->session->get('reader_id'));
        $this->submit('/compte/deconnexion');

        $failed = $this->submit('/compte/connexion', ['email' => 'awa@exemple.test', 'password' => 'mauvais']);
        self::assertStringContainsString('E-mail ou mot de passe incorrect', $this->body($failed));
        self::assertStringContainsString('E-mail ou mot de passe incorrect', $this->body($this->submit('/compte/connexion', ['email' => 'inconnu@exemple.test', 'password' => 'x'])), 'même message si le compte n’existe pas');
        foreach (range(2, 5) as $n) {
            $this->submit('/compte/connexion', ['email' => 'awa@exemple.test', 'password' => 'mauvais']);
        }
        $locked = $this->submit('/compte/connexion', ['email' => 'awa@exemple.test', 'password' => self::PASSWORD]);
        self::assertNull($this->session->get('reader_id'), 'verrouillé 15 minutes même avec le bon mot de passe');
        self::assertStringContainsString('15 minutes', $this->body($locked));
        $this->clock->advance('+16 minutes');
        $this->submit('/compte/connexion', ['email' => 'awa@exemple.test', 'password' => self::PASSWORD]);
        self::assertIsInt($this->session->get('reader_id'));
    }

    public function testReaderNeverGetsBackOfficeAccess(): void
    {
        $this->signup();
        self::assertRedirect('/redaction/connexion', $this->get('/redaction/tableau-de-bord'));
        self::assertRedirect('/redaction/connexion', $this->get('/redaction/articles'));
        // Un compte de la rédaction n'ouvre pas non plus l'espace lecteur
        $this->session->remove('reader_id');
        $this->loginAs($this->makeUser(['journaliste']));
        self::assertRedirect('/compte/connexion', $this->get('/compte'));
    }

    // Mot de passe oublié

    public function testPasswordResetByEmailLink(): void
    {
        $this->signup();
        $this->submit('/compte/deconnexion');
        $this->mailer->messages = [];

        $this->submit('/compte/mot-de-passe', ['email' => 'inconnu@exemple.test']);
        self::assertCount(0, $this->mailer->messages, 'rien n’est envoyé à une adresse inconnue');
        $answer = $this->body($this->submit('/compte/mot-de-passe', ['email' => 'awa@exemple.test']));
        self::assertStringContainsString('Si un compte existe', $answer, 'même réponse dans les deux cas');
        self::assertCount(1, $this->mailer->messages);
        $this->submit('/compte/mot-de-passe', ['email' => 'awa@exemple.test']);
        self::assertCount(1, $this->mailer->messages, 'un e-mail au plus toutes les 10 minutes');

        $link = $this->emailLink();
        self::assertStringStartsWith('/compte/mot-de-passe/', $link);
        self::assertSame(200, $this->get($link)->getStatusCode());
        $new = 'Nouveau-mot-de-passe-2';
        $this->submit($link, ['password' => $new, 'password_confirm' => $new]);
        self::assertRedirect('/compte', $this->submit('/compte/connexion', ['email' => 'awa@exemple.test', 'password' => $new]));
        $this->submit('/compte/deconnexion');
        $this->submit($link, ['password' => 'Encore-un-autre-3', 'password_confirm' => 'Encore-un-autre-3']);
        self::assertRedirect('/compte', $this->submit('/compte/connexion', ['email' => 'awa@exemple.test', 'password' => $new]), 'lien à usage unique');
    }

    public function testResetLinkExpiresAfterOneHour(): void
    {
        $this->signup();
        $this->submit('/compte/deconnexion');
        $this->submit('/compte/mot-de-passe', ['email' => 'awa@exemple.test']);
        $link = $this->emailLink();
        $this->clock->advance('+61 minutes');
        $this->submit($link, ['password' => 'Nouveau-mot-de-passe-2', 'password_confirm' => 'Nouveau-mot-de-passe-2']);
        $this->submit('/compte/connexion', ['email' => 'awa@exemple.test', 'password' => 'Nouveau-mot-de-passe-2']);
        self::assertNull($this->session->get('reader_id'));
    }

    // Langue du lecteur

    public function testEmailsAndPagesFollowTheReaderLanguage(): void
    {
        self::assertRedirect('/en/account/verify', $this->signup([], '/en/account/sign-up'));
        self::assertSame('en', $this->reader()['lang']);
        self::assertStringContainsString('Confirm your e-mail', $this->mailer->messages[0]['subject']);
        self::assertStringStartsWith('/en/account/email/', $this->emailLink());

        // Le lecteur choisit le français : les e-mails suivants sont en français
        $this->submit('/en/account/profile', ['name' => 'Awa Bello', 'lang' => 'fr']);
        $this->submit('/en/account/sign-out');
        $this->submit('/compte/mot-de-passe', ['email' => 'awa@exemple.test']);
        $last = $this->mailer->messages[array_key_last($this->mailer->messages)];
        self::assertStringContainsString('mot de passe', $last['subject']);
        self::assertStringStartsWith('/compte/mot-de-passe/', $this->emailLink());
        self::assertStringContainsString('Sign in', $this->body($this->get('/en/account/sign-in')));
    }

    // Préférences et suppression

    public function testPreferencesAreStoredEmptyAndReadyForLaterMilestones(): void
    {
        $this->signup();
        self::assertSame([], $this->service(Readers::class)->preferences((int) $this->reader()['id']));
        $this->service(Readers::class)->setPreferences((int) $this->reader()['id'], ['lettre_matin' => true]);
        self::assertSame(['lettre_matin' => true], $this->service(Readers::class)->preferences((int) $this->reader()['id']));
    }

    public function testReaderDeletesAccountAndPersonalData(): void
    {
        $this->signup();
        $this->submit('/compte/suppression', ['password' => 'mauvais']);
        self::assertNotSame([], $this->reader(), 'mot de passe exigé');
        $this->submit('/compte/suppression', ['password' => self::PASSWORD]);
        self::assertSame([], $this->reader());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM reader_tokens')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM reader_phone_codes')->fetchColumn());
        self::assertNull($this->session->get('reader_id'));
        // Le numéro et l'e-mail sont libérés
        self::assertRedirect('/compte/verification', $this->signup());
    }

    // Cache : jamais de page personnelle dans le cache

    public function testPagesForASignedInReaderAreNeverCached(): void
    {
        $dir = sys_get_temp_dir() . '/dds-cache-lecteur-' . bin2hex(random_bytes(4));
        $this->configure(['FEATURES_V2' => '1', 'PAGE_CACHE_DIR' => $dir]);
        $this->signup();
        self::assertSame(200, $this->get('/')->getStatusCode());
        self::assertFileDoesNotExist($dir . '/index.html', 'page vue par un lecteur connecté : pas de cache');
        $this->get('/compte');
        self::assertDirectoryDoesNotExist($dir . '/compte');

        $this->submit('/compte/deconnexion');
        $this->get('/');
        self::assertFileExists($dir . '/index.html', 'visiteur anonyme : la page est mise en cache');
        array_map('unlink', glob($dir . '/*.html') ?: []);
        @rmdir($dir);
    }
}
