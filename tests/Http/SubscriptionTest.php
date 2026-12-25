<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Ads\AdPolicy;
use App\Readers\Subscriptions\SubscriptionRefused;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;
use Tests\Support\Subscribers;

/**
 * T085 (US12, FR-012, FR-018, SC-006) : aucun accès payant sans paiement vérifié auprès de la passerelle,
 * notification en double sans effet, essai unique par numéro, comptes rattachés, archives, résiliation.
 */
final class SubscriptionTest extends AppTestCase
{
    use Publishes;
    use Subscribers;

    private int $section;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubscribers();
        $this->section = $this->makeSection('Économie', 'Economy');
    }

    // Scénarios 4 et 5 : accès fermé tant que la passerelle n'a pas confirmé

    public function testAccessStaysClosedUntilTheGatewayConfirms(): void
    {
        $reader = $this->makeReader('awa@exemple.cm');
        $article = $this->paidArticle($this->section);
        $this->setPrice('essentiel', 3000);

        $payment = $this->subscriptions()->subscribe($reader, 'essentiel', 'mois', 'ORANGE_CMR');
        self::assertCount(1, $this->gateway->deposits);
        self::assertSame(3000, (int) $this->gateway->deposits[0]['amount']);
        self::assertSame('237690000101', $this->gateway->deposits[0]['phone'], 'numéro au format MSISDN, sans +');
        self::assertSame('ORANGE_CMR', $this->gateway->deposits[0]['provider']);
        self::assertNull($this->subscriptions()->access($reader), 'abonnement « en attente » : rien d’ouvert');
        self::assertFalse($this->subscriptions()->canRead($this->articleRow($article), $reader));

        self::assertSame('en_attente', $this->subscriptions()->check($payment), 'statut vérifié auprès de la passerelle : toujours en cours');
        $this->gateway->fail($this->gateway->lastId());
        self::assertSame('echoue', $this->subscriptions()->check($payment));
        self::assertNull($this->subscriptions()->access($reader), 'paiement échoué : accès fermé (SC-006)');

        $payment = $this->subscriptions()->subscribe($reader, 'essentiel', 'mois');
        $this->gateway->complete($this->gateway->lastId());
        self::assertSame('confirme', $this->subscriptions()->check($payment));
        $access = $this->subscriptions()->access($reader);
        self::assertNotNull($access);
        self::assertSame('essentiel', $access->plan);
        self::assertSame('2027-02-15 08:00:00', $access->endsAt, 'un mois à partir du paiement');
        self::assertTrue($this->subscriptions()->canRead($this->articleRow($article), $reader));

        // Reçu par e-mail et par SMS (scénario 4, T093)
        self::assertContains('awa@exemple.cm', $this->mailer->recipients());
        self::assertCount(1, $this->sms->to('+237690000101'));
        self::assertStringContainsString('3 000 FCFA', $this->sms->to('+237690000101')[0]['message']);
    }

    public function testNotificationIsVerifiedAndADuplicateHasNoEffect(): void
    {
        $reader = $this->makeReader('awa@exemple.cm');
        $this->setPrice('essentiel', 3000);
        $this->subscriptions()->subscribe($reader, 'essentiel', 'mois');
        $tx = $this->gateway->lastId();
        $now = strtotime('2027-01-15 08:00:00 UTC');

        // Notification qui annonce un paiement abouti alors que la passerelle dit encore « en cours » : rien ne s'ouvre
        [$body, $headers] = $this->gateway->notification($tx, $now, 'd-0', 'COMPLETED');
        self::assertSame(200, $this->raw('POST', '/webhooks/apisungku', $body, $headers)->getStatusCode());
        self::assertNull($this->subscriptions()->access($reader), 'jamais sur la seule foi d’une notification');

        $this->gateway->complete($tx);
        [$body, $headers] = $this->gateway->notification($tx, $now, 'd-1');
        $bad = $headers;
        $bad['X-Apisungku-Signature'] = 'sha256=' . str_repeat('0', 64);
        self::assertSame(401, $this->raw('POST', '/webhooks/apisungku', $body, $bad)->getStatusCode(), 'signature fausse');
        [$oldBody, $oldHeaders] = $this->gateway->notification($tx, $now - 3600, 'd-old');
        self::assertSame(401, $this->raw('POST', '/webhooks/apisungku', $oldBody, $oldHeaders)->getStatusCode(), 'notification trop ancienne : rejeu refusé');
        self::assertNull($this->subscriptions()->access($reader));

        self::assertSame(200, $this->raw('POST', '/webhooks/apisungku', $body, $headers)->getStatusCode());
        $access = $this->subscriptions()->access($reader);
        self::assertNotNull($access, 'accès ouvert sans reconnexion');
        $end = $access->endsAt;

        // La même notification, puis une autre livraison du même paiement : aucun effet
        self::assertSame(200, $this->raw('POST', '/webhooks/apisungku', $body, $headers)->getStatusCode());
        [$again, $againHeaders] = $this->gateway->notification($tx, $now, 'd-2');
        self::assertSame(200, $this->raw('POST', '/webhooks/apisungku', $again, $againHeaders)->getStatusCode());
        self::assertSame($end, $this->subscriptions()->access($reader)->endsAt, 'pas de mois en plus');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM payments WHERE status = 'confirme'")->fetchColumn());
        self::assertCount(1, $this->sms->sent, 'un seul reçu');
    }

    // Scénario 3 : essai de 7 jours, une fois par numéro, sans paiement automatique

    public function testTrialOncePerPhoneAndEndsWithoutPayment(): void
    {
        $reader = $this->makeReader('awa@exemple.cm', '+237690000101');
        $this->subscriptions()->startTrial($reader);
        $access = $this->subscriptions()->access($reader);
        self::assertSame('integral', $access->plan);
        self::assertTrue($access->trial);
        self::assertTrue($access->pdf);

        try {
            $this->subscriptions()->startTrial($reader);
            self::fail('second essai accepté');
        } catch (SubscriptionRefused $e) {
            self::assertSame('trial_used', $e->getMessage());
        }

        // Compte supprimé puis recréé avec le même numéro : l'essai reste consommé
        $this->pdo->exec("DELETE FROM subscription_members WHERE reader_id = $reader");
        $this->pdo->exec("UPDATE subscriptions SET reader_id = NULL WHERE reader_id = $reader");
        $this->pdo->exec("DELETE FROM readers WHERE id = $reader");
        $again = $this->makeReader('awa2@exemple.cm', '+237690000101');
        $this->expectRefusal('trial_used', fn () => $this->subscriptions()->startTrial($again));

        // Numéro non vérifié : pas d'essai
        $unverified = $this->makeReader('ali@exemple.cm', '+237690000102');
        $this->pdo->exec("UPDATE readers SET phone_verified_at = NULL WHERE id = $unverified");
        $this->expectRefusal('phone_unverified', fn () => $this->subscriptions()->startTrial($unverified));

        $this->clock->advance('+7 days +1 minute');
        $this->subscriptions()->runRenewals();
        self::assertNull($this->subscriptions()->access($again) ?? $this->subscriptions()->access($reader));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn(), 'aucun paiement automatique');
        self::assertCount(0, $this->gateway->deposits, 'aucune demande de paiement');
        self::assertSame('echue', $this->pdo->query('SELECT status FROM subscriptions WHERE trial = 1')->fetchColumn());
        self::assertNotNull($this->pdo->query('SELECT trial_offer_sent_at FROM subscriptions WHERE trial = 1')->fetchColumn(), 'une offre est proposée');
    }

    // Scénarios 6 et 14 : comptes rattachés

    public function testIntegralHasTwoAccountsAtMostAndEssentielOne(): void
    {
        $holder = $this->makeReader('awa@exemple.cm', '+237690000101');
        $second = $this->makeReader('ali@exemple.cm', '+237690000102');
        $third = $this->makeReader('fadi@exemple.cm', '+237690000103');
        $this->paidSubscription($holder, 'integral');

        $this->subscriptions()->addMember($holder, 'ALI@exemple.cm ');
        self::assertSame('integral', $this->subscriptions()->access($second)->plan, 'le second compte accède aux contenus');
        $this->expectRefusal('member_limit', fn () => $this->subscriptions()->addMember($holder, 'fadi@exemple.cm'));
        self::assertNull($this->subscriptions()->access($third));
        $this->expectRefusal('member_unknown', fn () => $this->subscriptions()->addMember($holder, 'personne@exemple.cm'));

        $this->subscriptions()->removeMember($holder, $second);
        self::assertNull($this->subscriptions()->access($second));

        $solo = $this->makeReader('solo@exemple.cm', '+237690000104');
        $this->paidSubscription($solo, 'essentiel');
        $this->expectRefusal('member_limit', fn () => $this->subscriptions()->addMember($solo, 'fadi@exemple.cm'));
    }

    // Scénario 11 : archives de plus de 12 mois réservées à l'Intégral

    public function testArchivesAreReservedToIntegral(): void
    {
        $old = $this->paidArticle($this->section, 'Archive payante');
        $this->pdo->exec("UPDATE articles SET first_published_at = '2025-12-01 08:00:00' WHERE id = $old");
        $free = $this->publishedIn($this->section, 'Archive gratuite', 'Free archive');
        $this->pdo->exec("UPDATE articles SET first_published_at = '2025-12-01 08:00:00' WHERE id = $free");
        $recent = $this->paidArticle($this->section, 'Payant récent');

        $essentiel = $this->makeReader('awa@exemple.cm', '+237690000101');
        $this->paidSubscription($essentiel, 'essentiel');
        $integral = $this->makeReader('ali@exemple.cm', '+237690000102');
        $this->paidSubscription($integral, 'integral');

        self::assertTrue($this->subscriptions()->canRead($this->articleRow($recent), $essentiel));
        self::assertFalse($this->subscriptions()->canRead($this->articleRow($old), $essentiel), 'archive payante : Intégral seulement');
        self::assertTrue($this->subscriptions()->canRead($this->articleRow($old), $integral));
        self::assertTrue($this->subscriptions()->canRead($this->articleRow($free), null), 'article non coché : gratuit pour tous');

        $this->loginReader($essentiel);
        $rest = $this->get("/abonnement/suite/$old");
        self::assertSame(403, $rest->getStatusCode());
        self::assertStringContainsString('Intégral', $this->body($rest), 'offre Intégral');
        self::assertStringNotContainsString('Paragraphe numéro 4', $this->body($rest));
    }

    // Scénario 9 : résiliation en fin de période

    public function testCancellationKeepsAccessUntilTheEndOfThePaidPeriod(): void
    {
        $reader = $this->makeReader('awa@exemple.cm');
        $this->paidSubscription($reader, 'essentiel');
        $this->subscriptions()->cancel($reader);

        self::assertNotNull($this->subscriptions()->access($reader), 'accès gardé jusqu’à la fin de la période payée');
        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertCount(1, $this->gateway->deposits, 'aucune demande de renouvellement après une résiliation');
        $this->clock->freeze('2027-02-15 08:01:00');
        $this->subscriptions()->runRenewals();
        self::assertNull($this->subscriptions()->access($reader), 'pas de grâce après une résiliation');
    }

    // Scénario 1 : chapeau et premières lignes en cache, suite après contrôle

    public function testPaywallKeepsTheCachedPageTheSameForEveryone(): void
    {
        $dir = sys_get_temp_dir() . '/dds-cache-' . bin2hex(random_bytes(4));
        $this->configure(['PAGE_CACHE_DIR' => $dir]);
        $article = $this->paidArticle($this->section);
        $url = $this->service(\App\Public\ArticleUrls::class)->forArticle($article)["article:$article:fr"];

        $page = $this->body($this->get($url));
        self::assertStringContainsString('Chapeau', $page);
        self::assertStringContainsString('Paragraphe numéro 3.', $page, '3 paragraphes gratuits par défaut');
        self::assertStringNotContainsString('Paragraphe numéro 4.', $page);
        self::assertStringContainsString('data-paywall="' . $article . '"', $page);
        self::assertStringContainsString('"isAccessibleForFree":false', $page);
        self::assertStringContainsString('"cssSelector":".paywall__rest"', $page, 'contenu payant signalé aux moteurs (scénario 12)');
        self::assertFileExists($dir . $url . '/index.html', 'la page payante reste en cache');

        // La suite : refusée à un visiteur, servie à un abonné, jamais en cache
        $refused = $this->get("/abonnement/suite/$article");
        self::assertSame(403, $refused->getStatusCode());
        self::assertStringContainsString('/abonnement', $this->body($refused), 'offre');
        $reader = $this->makeReader('awa@exemple.cm');
        $this->paidSubscription($reader, 'essentiel');
        $this->loginReader($reader);
        $rest = $this->get("/abonnement/suite/$article");
        self::assertSame(200, $rest->getStatusCode());
        self::assertStringContainsString('Paragraphe numéro 4.', $this->body($rest));
        self::assertStringContainsString('Paragraphe numéro 6.', $this->body($rest));
        self::assertStringNotContainsString('Paragraphe numéro 3.', $this->body($rest));
        self::assertStringContainsString('no-store', $rest->getHeaderLine('Cache-Control'));

        // Nombre de paragraphes gratuits réglable
        $this->pdo->exec("UPDATE subscription_settings SET value = '1' WHERE name = 'free_blocks'");
        $this->session->remove('reader_id');
        array_map('unlink', glob($dir . $url . '/index.html') ?: []);
        $page = $this->body($this->get($url));
        self::assertStringContainsString('Paragraphe numéro 1.', $page);
        self::assertStringNotContainsString('Paragraphe numéro 2.', $page);

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    public function testBeforeV2PaidArticlesStayOpenAndPagesDoNotExist(): void
    {
        $this->configure(['FEATURES_V2' => 'false']);
        $article = $this->paidArticle($this->section);
        $url = $this->service(\App\Public\ArticleUrls::class)->forArticle($article)["article:$article:fr"];

        self::assertStringContainsString('Paragraphe numéro 6.', $this->body($this->get($url)), 'pas de paywall sans moyen de s’abonner');
        foreach (['/abonnement', '/en/subscribe', "/abonnement/suite/$article", '/edition-du-jour', '/compte/abonnement'] as $path) {
            self::assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame(404, $this->raw('POST', '/webhooks/apisungku', '{}', [])->getStatusCode());
    }

    // US13, scénario 2 : pas de publicité pour l'Intégral et l'Entreprise

    public function testAdFreeCookieFollowsThePlan(): void
    {
        $integral = $this->makeReader('awa@exemple.cm', '+237690000101');
        $this->paidSubscription($integral, 'integral');
        $this->loginReader($integral);
        self::assertStringContainsString(AdPolicy::COOKIE . '=1', $this->get('/abonnement')->getHeaderLine('Set-Cookie'));

        $essentiel = $this->makeReader('ali@exemple.cm', '+237690000102');
        $this->paidSubscription($essentiel, 'essentiel');
        $this->loginReader($essentiel);
        $response = $this->request('GET', '/abonnement', [], ['Cookie' => AdPolicy::COOKIE . '=1']);
        self::assertStringContainsString(AdPolicy::COOKIE . '=;', $response->getHeaderLine('Set-Cookie'), 'cookie retiré : l’Essentiel voit la publicité');
    }

    public function testSubscriptionPageShowsPlansAndYearIsTenMonths(): void
    {
        $this->setPrice('essentiel', 3000);
        $this->setPrice('integral', 5000);
        $body = $this->body($this->get('/abonnement'));
        self::assertStringContainsString('3 000 FCFA', $body);
        self::assertStringContainsString('30 000 FCFA', $body, 'l’année vaut 10 mois');
        self::assertStringContainsString('50 000 FCFA', $body);
        self::assertStringContainsString('Entreprise', $body);
        self::assertStringContainsString('Business', $this->body($this->get('/en/subscribe')));
    }

    public function testSubscribeFormRequiresAVerifiedReader(): void
    {
        $this->setPrice('essentiel', 3000);
        $response = $this->submit('/abonnement/souscrire', ['plan' => 'essentiel', 'period' => 'an']);
        self::assertRedirect('/compte/connexion', $response);

        $reader = $this->makeReader('awa@exemple.cm');
        $this->loginReader($reader);
        $response = $this->submit('/abonnement/souscrire', ['plan' => 'essentiel', 'period' => 'an', 'operator' => 'MTN_MOMO_CMR']);
        self::assertSame(303, $response->getStatusCode());
        self::assertMatchesRegularExpression('#^/abonnement/paiement/\d+$#', $response->getHeaderLine('Location'));
        self::assertSame(30000, (int) $this->gateway->deposits[0]['amount']);
        $status = $this->get($response->getHeaderLine('Location'));
        self::assertStringContainsString('téléphone', $this->body($status));
        self::assertStringContainsString('no-store', $status->getHeaderLine('Cache-Control'));

        $other = $this->makeReader('ali@exemple.cm', '+237690000102');
        $this->loginReader($other);
        self::assertSame(404, $this->get($response->getHeaderLine('Location'))->getStatusCode(), 'paiement d’un autre lecteur');
    }

    // Scénarios 6, 9 et 14 par les pages : espace abonné, rattachement, reçu, résiliation, essai

    public function testSubscriberSpacePages(): void
    {
        $holder = $this->makeReader('awa@exemple.cm', '+237690000101');
        $this->makeReader('ali@exemple.cm', '+237690000102');
        $this->paidSubscription($holder, 'integral');
        $this->loginReader($holder);

        self::assertSame(303, $this->submit('/compte/abonnement/membres', ['email' => 'ali@exemple.cm'])->getStatusCode());
        $page = $this->get('/compte/abonnement');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('ali@exemple.cm', $this->body($page));
        self::assertStringContainsString('no-store', $page->getHeaderLine('Cache-Control'));
        $receipt = (int) $this->pdo->query("SELECT id FROM payments WHERE status = 'confirme'")->fetchColumn();
        self::assertStringContainsString('3 000 FCFA', $this->body($this->get("/compte/abonnement/recus/$receipt")));
        self::assertSame(200, $this->get("/en/account/subscription/receipts/$receipt")->getStatusCode());
        self::assertSame(303, $this->submit('/compte/abonnement/resilier')->getStatusCode());
        self::assertSame('resiliee', $this->pdo->query('SELECT status FROM subscriptions')->fetchColumn());

        $other = $this->makeReader('fadi@exemple.cm', '+237690000103');
        $this->loginReader($other);
        self::assertSame(404, $this->get("/compte/abonnement/recus/$receipt")->getStatusCode(), 'reçu d’un autre lecteur');
        self::assertSame(303, $this->submit('/abonnement/essai')->getStatusCode());
        self::assertTrue($this->subscriptions()->access($other)->trial);
        self::assertStringContainsString('Intégral', $this->body($this->get('/compte/abonnement')));
    }

    /** @return array<string, mixed> */
    private function articleRow(int $id): array
    {
        return $this->pdo->query("SELECT * FROM articles WHERE id = $id")->fetch();
    }

    private function expectRefusal(string $code, callable $action): void
    {
        try {
            $action();
            self::fail("refus « $code » attendu");
        } catch (SubscriptionRefused $e) {
            self::assertSame($code, $e->getMessage());
        }
    }
}
