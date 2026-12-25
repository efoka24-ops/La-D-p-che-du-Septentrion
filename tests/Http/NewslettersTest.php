<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Container;
use App\Integrations\Mail\BulkMailer;
use App\Kernel;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Workflow;
use App\Readers\Newsletters\Editions;
use App\Readers\Newsletters\NewsletterRefused;
use App\Readers\Newsletters\Newsletters;
use App\Readers\Newsletters\SendJob;
use Tests\Support\AppTestCase;
use Tests\Support\FakeBulkMailer;
use Tests\Support\Publishes;

/** T080 à T082 (US11, FR-011) : double confirmation, désabonnement immédiat, lettre du matin à 7 h dans la langue de chacun. */
final class NewslettersTest extends AppTestCase
{
    use Publishes;

    private FakeBulkMailer $bulk;
    private int $section;
    private CurrentUser $rc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bulk = new FakeBulkMailer();
        $this->overrides[BulkMailer::class] = $this->bulk;
        $this->configure(['FEATURES_V2' => '1']);
        $this->rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef'], 'rc@exemple.test'));
        $this->section = $this->service(Sections::class)->create($this->rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
    }

    private function newsletters(): Newsletters
    {
        return $this->service(Newsletters::class);
    }

    private function editions(): Editions
    {
        return $this->service(Editions::class);
    }

    /** Dernier lien de confirmation reçu par une adresse (chemin relatif). */
    private function confirmLink(string $email): string
    {
        $mails = array_values(array_filter($this->mailer->messages, fn ($m) => $m['to'] === $email));
        self::assertNotEmpty($mails, "e-mail de confirmation pour $email");
        self::assertSame(1, preg_match('#https://www\.exemple\.test(/(?:lettres/confirmation|en/newsletters/confirm)/[a-f0-9]{64})#', end($mails)['body'], $m));

        return $m[1];
    }

    private function confirmed(string $email, string $lang = 'fr', array $lists = ['matin']): void
    {
        $this->newsletters()->subscribe($email, $lang, $lists, true);
        $token = basename($this->confirmLink($email));
        self::assertNotNull($this->newsletters()->confirm($token));
    }

    /** Édition programmée pour le 16/01/2027 à 7 h avec les articles donnés. @param list<int> $ids */
    private function morningEdition(array $ids): int
    {
        $id = $this->editions()->compose($this->rc, ['date' => '2027-01-16', 'intro_fr' => 'Bonjour <b>Maroua</b>', 'intro_en' => 'Good morning', 'article_ids' => $ids]);
        $this->editions()->schedule($this->rc, $id);

        return $id;
    }

    /** Démarre l'édition à 7 h et vide la file des paquets. */
    private function sendAtSeven(): void
    {
        $this->clock->freeze('2027-01-16 06:00:00');
        self::assertSame(1, $this->editions()->startDue());
        foreach ($this->editions()->recent() as $edition) {
            while (!$this->editions()->deliverPacket((int) $edition['id'])) {
            }
        }
    }

    // Jalon : rien avant la V2

    public function testEverythingIsHiddenBeforeV2(): void
    {
        $this->configure(['FEATURES_V2' => '0']);
        foreach (['/lettres', '/en/newsletters', '/redaction/lettres'] as $path) {
            self::assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
        self::assertStringNotContainsString('/lettres', $this->body($this->get('/')), 'pas de lien vers les lettres avant la V2');
        $this->loginAs($this->rc->id);
        self::assertStringNotContainsString('/redaction/lettres', $this->body($this->get('/redaction/tableau-de-bord')), 'pas d’entrée de menu avant la V2');
    }

    // Scénario 1 : double confirmation, ouverte aux non-abonnés

    public function testNothingIsSentBeforeTheConfirmationClick(): void
    {
        $id = $this->publishedIn($this->section, 'Le coton repart', 'Cotton bounces back');
        $form = $this->get('/lettres');
        self::assertSame(200, $form->getStatusCode());
        self::assertStringContainsString('no-store', $form->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('La lettre du matin', $this->body($form));
        self::assertStringContainsString('value="rubrique-' . $this->section . '"', $this->body($form), 'une lettre par rubrique');

        // Lecteur sans compte ni abonnement
        $sent = $this->submit('/lettres', ['email' => '  Awa@Exemple.TEST ', 'lists' => ['matin'], 'consent' => '1', 'lang' => 'fr']);
        self::assertSame(200, $sent->getStatusCode());
        self::assertStringContainsString('Vérifiez votre boîte', $this->body($sent));
        self::assertSame(['awa@exemple.test'], $this->mailer->recipients(), 'adresse ramenée en minuscules');
        self::assertStringContainsString('Confirmez', $this->mailer->messages[0]['subject']);

        $this->morningEdition([$id]);
        $this->sendAtSeven();
        self::assertSame([], $this->bulk->to('awa@exemple.test'), 'rien ne part avant la confirmation');

        // Le lien ouvre une page avec un bouton : un robot qui suit le lien ne confirme rien
        $link = $this->confirmLink('awa@exemple.test');
        $page = $this->get($link);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Je confirme mon inscription', $this->body($page));
        self::assertNull($this->pdo->query("SELECT confirmed_at FROM newsletter_subscribers")->fetchColumn());

        $done = $this->request('POST', $link); // sans session ni jeton anti-CSRF : le lien suffit
        self::assertSame(200, $done->getStatusCode());
        self::assertStringContainsString('inscription est confirmée', $this->body($done));
        self::assertSame(410, $this->get($link)->getStatusCode(), 'lien à usage unique');

        $this->clock->freeze('2027-01-16 08:00:00');
        $id2 = $this->editions()->compose($this->rc, ['date' => '2027-01-17', 'article_ids' => [$id]]);
        $this->editions()->schedule($this->rc, $id2);
        $this->clock->freeze('2027-01-17 06:00:00');
        $this->editions()->startDue();
        $this->editions()->deliverPacket($id2);
        self::assertCount(1, $this->bulk->to('awa@exemple.test'), 'envoyée une fois confirmée');
    }

    public function testInputsAreCheckedAndCleaned(): void
    {
        $bad = $this->submit('/lettres', ['email' => '<script>alert(1)</script>@exemple.test', 'lists' => ['matin'], 'consent' => '1']);
        self::assertSame(422, $bad->getStatusCode());
        self::assertStringNotContainsString('<script>alert', $this->body($bad), 'saisie jamais renvoyée telle quelle');
        self::assertSame(422, $this->submit('/lettres', ['email' => 'awa@exemple.test', 'lists' => ['matin']])->getStatusCode(), 'consentement exigé');
        self::assertSame(422, $this->submit('/lettres', ['email' => 'awa@exemple.test', 'lists' => ['inconnue'], 'consent' => '1'])->getStatusCode(), 'lettre inconnue ignorée');
        self::assertSame([], $this->mailer->messages);

        // Inscription en anglais : confirmation en anglais, lettres en anglais
        $this->submit('/en/newsletters', ['email' => 'john@exemple.test', 'lists' => ['matin'], 'consent' => '1', 'lang' => 'en']);
        self::assertSame('Confirm your newsletter subscription', $this->mailer->messages[0]['subject']);
        self::assertStringContainsString('/en/newsletters/confirm/', $this->mailer->messages[0]['body']);
        self::assertSame('en', $this->pdo->query("SELECT lang FROM newsletter_subscribers WHERE email = 'john@exemple.test'")->fetchColumn());

        // Pas d'e-mail en rafale vers une adresse tierce
        $this->submit('/en/newsletters', ['email' => 'john@exemple.test', 'lists' => ['matin'], 'consent' => '1', 'lang' => 'en']);
        self::assertCount(1, $this->mailer->messages, 'une confirmation au plus toutes les 10 minutes');
    }

    // Scénario 2 : 7 h, heure du Cameroun, dans la langue de chacun

    public function testMorningLetterLeavesAtSevenInEachReadersLanguage(): void
    {
        $coton = $this->publishedIn($this->section, 'Le coton repart', 'Cotton bounces back');
        $route = $this->publishedIn($this->section, 'La route Maroua-Mora', 'The Maroua-Mora road');
        $this->confirmed('awa@exemple.test', 'fr');
        $this->confirmed('john@exemple.test', 'en');
        $edition = $this->morningEdition([$route, $coton]);

        $this->clock->freeze('2027-01-16 05:59:00'); // 6 h 59 à Maroua
        self::assertSame(0, $this->editions()->startDue());
        $task = array_values(array_filter((require Kernel::ROOT . '/app/schedule.php')($this->container()), fn ($t) => $t['name'] === 'lettres'))[0];
        $this->clock->freeze('2027-01-16 06:00:00'); // 7 h
        self::assertSame(1, ($task['run'])(), 'le cron démarre la lettre à 7 h');
        $job = new SendJob($this->editions());
        $job->handle(['edition_id' => $edition]);

        [$fr] = $this->bulk->to('awa@exemple.test');
        self::assertStringContainsString('La lettre du matin', $fr->subject);
        self::assertStringContainsString('16/01/2027', $fr->subject);
        self::assertStringContainsString('Le coton repart', $fr->text);
        self::assertStringContainsString('https://www.exemple.test/economie/', $fr->text);
        self::assertStringContainsString('Bonjour Maroua', $fr->text, 'chapeau en texte brut');
        self::assertLessThan(strpos($fr->text, 'Le coton repart'), strpos($fr->text, 'La route Maroua-Mora'), 'ordre choisi par la rédaction');
        self::assertStringContainsString('Le coton repart', $fr->html);
        self::assertStringNotContainsString('Cotton bounces back', $fr->text);

        [$en] = $this->bulk->to('john@exemple.test');
        self::assertStringContainsString('The morning briefing', $en->subject);
        self::assertStringContainsString('Cotton bounces back', $en->text);
        self::assertStringContainsString('https://www.exemple.test/en/economy/', $en->text);
        self::assertStringContainsString('Good morning', $en->text);

        foreach ([$fr, $en] as $m) {
            self::assertMatchesRegularExpression('#^<https://www\.exemple\.test/(lettres/desabonnement|en/newsletters/unsubscribe)/[0-9]+\.[a-f0-9]{64}/matin>$#', $m->headers['List-Unsubscribe']);
            self::assertSame('List-Unsubscribe=One-Click', $m->headers['List-Unsubscribe-Post']);
            self::assertStringContainsString(trim($m->headers['List-Unsubscribe'], '<>'), $m->text, 'lien de désabonnement dans chaque e-mail');
        }
        $row = $this->editions()->find($edition);
        self::assertSame(['envoyee', 2, 2, 0], [$row['status'], (int) $row['total'], (int) $row['sent'], (int) $row['failed']]);
    }

    public function testOnlyPublishedArticlesEverReachALetter(): void
    {
        $published = $this->publishedIn($this->section, 'Le coton repart', 'Cotton bounces back');
        $removed = $this->publishedIn($this->section, 'Article retiré', 'Withdrawn story');
        $rcUser = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $draft = $this->service(\App\Newsroom\Articles\Articles::class)->create($rcUser, $this->section);
        try {
            $this->editions()->compose($this->rc, ['date' => '2027-01-16', 'article_ids' => [$published, $draft]]);
            self::fail('un brouillon ne peut pas figurer dans une lettre');
        } catch (NewsletterRefused $e) {
            self::assertSame(422, $e->getCode());
        }
        self::assertNotContains($draft, array_column($this->editions()->candidates(), 'id'));

        $this->confirmed('awa@exemple.test');
        $this->morningEdition([$published, $removed]);
        $this->service(Workflow::class)->unpublish($rcUser, $removed, 'Erreur factuelle grave');
        $this->sendAtSeven();
        [$mail] = $this->bulk->to('awa@exemple.test');
        self::assertStringContainsString('Le coton repart', $mail->text);
        self::assertStringNotContainsString('Article retiré', $mail->text, 'dépublié entre-temps : absent');
    }

    // Scénario 3 : désabonnement immédiat, sans connexion

    public function testUnsubscribeIsImmediateWithoutSigningIn(): void
    {
        $id = $this->publishedIn($this->section, 'Le coton repart', 'Cotton bounces back');
        $this->confirmed('awa@exemple.test', 'fr', ['matin', 'rubrique-' . $this->section]);
        $this->confirmed('ali@exemple.test');
        $this->morningEdition([$id]);
        $this->sendAtSeven();
        [$mail] = $this->bulk->to('awa@exemple.test');
        $url = substr(trim($mail->headers['List-Unsubscribe'], '<>'), strlen('https://www.exemple.test'));

        $page = $this->get($url);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Me désabonner de La lettre du matin', $this->body($page));
        self::assertSame(404, $this->get(preg_replace('/\.[a-f0-9]{8}/', '.00000000', $url))->getStatusCode(), 'signature vérifiée');

        // Désabonnement en un clic de la messagerie (RFC 8058) : POST sans session ni jeton anti-CSRF
        $done = $this->request('POST', $url, ['List-Unsubscribe' => 'One-Click']);
        self::assertSame(200, $done->getStatusCode());
        self::assertStringContainsString('vous ne recevrez plus La lettre du matin', $this->body($done));
        $left = $this->pdo->query("SELECT l.code FROM newsletter_subscriptions s JOIN newsletter_lists l ON l.id = s.list_id JOIN newsletter_subscribers sub ON sub.id = s.subscriber_id WHERE sub.email = 'awa@exemple.test'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['rubrique-' . $this->section], $left, 'seule la lettre du matin est retirée');

        // Une édition en cours d'envoi ne la sert plus
        $this->clock->freeze('2027-01-16 08:00:00');
        $next = $this->editions()->compose($this->rc, ['date' => '2027-01-17', 'article_ids' => [$id]]);
        $this->editions()->schedule($this->rc, $next);
        $this->clock->freeze('2027-01-17 06:00:00');
        $this->editions()->startDue();
        $this->request('POST', str_replace('/matin', '/toutes', $url)); // puis de toutes : l'inscrit est effacé
        $this->editions()->deliverPacket($next);
        self::assertCount(1, $this->bulk->to('awa@exemple.test'), 'plus rien après le désabonnement');
        self::assertCount(2, $this->bulk->to('ali@exemple.test'));
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM newsletter_subscribers WHERE email = 'awa@exemple.test'")->fetchColumn(), 'adresse effacée');
    }

    // T081 : paquets cadencés, reprise après arrêt

    public function testPacketsAreThrottledAndResumeAfterAStop(): void
    {
        $this->configure(['FEATURES_V2' => '1', 'NEWSLETTER_PER_MINUTE' => '2']);
        $id = $this->publishedIn($this->section, 'Le coton repart', 'Cotton bounces back');
        foreach (['a', 'b', 'c', 'd', 'e'] as $n) {
            $this->confirmed("$n@exemple.test");
        }
        $this->bulk->failing = ['c@exemple.test'];
        $edition = $this->morningEdition([$id]);
        $this->clock->freeze('2027-01-16 06:00:00');
        $this->editions()->startDue();

        $job = new SendJob($this->editions());
        $job->handle(['edition_id' => $edition]);
        self::assertCount(2, $this->bulk->messages, '2 messages par minute');
        $queued = $this->pdo->query("SELECT available_at FROM jobs WHERE handler = 'lettres.envoyer' AND done_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
        self::assertSame('2027-01-16 06:01:00', $queued, 'la suite dans une minute');

        // Arrêt du cron entre deux paquets : les lignes « à envoyer » restent et l'envoi reprend sans doublon
        while (!$this->editions()->deliverPacket($edition)) {
        }
        self::assertSame(['a@exemple.test', 'b@exemple.test', 'd@exemple.test', 'e@exemple.test'], array_map(fn ($m) => $m->to, $this->bulk->messages));
        $row = $this->editions()->find($edition);
        self::assertSame(['envoyee', 5, 4, 1], [$row['status'], (int) $row['total'], (int) $row['sent'], (int) $row['failed']]);
        self::assertSame('boîte refusée', $this->pdo->query("SELECT error FROM newsletter_deliveries WHERE status = 'echec'")->fetchColumn());
    }

    // T082 : lettres de rubrique

    public function testSectionLetterCarriesOnlyNewStoriesOfTheSection(): void
    {
        $other = $this->service(Sections::class)->create($this->rc, ['name_fr' => 'Sport', 'name_en' => 'Sport']);
        $this->publishedIn($this->section, 'Le coton repart', 'Cotton bounces back');
        $this->publishedIn($other, 'Coton Sport gagne', 'Coton Sport wins');
        $this->confirmed('awa@exemple.test', 'fr', ['rubrique-' . $this->section]);

        $this->clock->freeze('2027-01-16 06:00:00');
        self::assertSame(1, $this->editions()->sectionLetters());
        foreach ($this->editions()->recent() as $e) {
            $this->editions()->deliverPacket((int) $e['id']);
        }
        [$mail] = $this->bulk->to('awa@exemple.test');
        self::assertStringContainsString('Économie : les derniers articles', $mail->subject);
        self::assertStringContainsString('Le coton repart', $mail->text);
        self::assertStringNotContainsString('Coton Sport gagne', $mail->text);

        $this->clock->freeze('2027-01-17 06:00:00');
        self::assertSame(0, $this->editions()->sectionLetters(), 'rien de nouveau : pas de lettre');
    }

    // Back-office : composition par la rédaction

    public function testNewsroomComposesPreviewsAndSchedules(): void
    {
        $id = $this->publishedIn($this->section, 'Le coton repart', 'Cotton bounces back');
        $journaliste = $this->makeUser(['journaliste'], 'j@exemple.test', sections: [$this->section]);
        $this->loginAs($journaliste);
        self::assertSame(403, $this->get('/redaction/lettres')->getStatusCode());

        $sr = $this->makeUser(['secretaire_redaction'], 'sr@exemple.test');
        $this->loginAs($sr);
        $index = $this->get('/redaction/lettres');
        self::assertSame(200, $index->getStatusCode());
        self::assertStringContainsString('Le coton repart', $this->body($index), 'articles publiés proposés');
        self::assertStringContainsString('href="/redaction/lettres"', $this->body($index), 'entrée de menu');

        $created = $this->submit('/redaction/lettres', ['date' => '2027-01-16', 'intro_fr' => 'Bonjour', 'intro_en' => 'Hello', 'article_ids' => [(string) $id], 'action' => 'programmer']);
        self::assertSame(303, $created->getStatusCode());
        $edition = (int) basename($created->getHeaderLine('Location'));
        self::assertSame('programmee', $this->editions()->find($edition)['status']);
        $show = $this->body($this->get("/redaction/lettres/$edition?langue=en"));
        self::assertStringContainsString('The morning briefing', $show);
        self::assertStringContainsString('Cotton bounces back', $show, 'aperçu dans la langue choisie');

        // Un jour passé est refusé et la lettre programmée garde sa date : elle ne part pas sur-le-champ
        $this->submit("/redaction/lettres/$edition", ['date' => '2027-01-14', 'article_ids' => [(string) $id], 'action' => 'programmer']);
        $row = $this->editions()->find($edition);
        self::assertSame(['2027-01-16 06:00:00', 'programmee'], [$row['send_at'], $row['status']]);
        self::assertSame(0, $this->editions()->startDue());
        self::assertSame('lettre.programmation', $this->audit('lettre.programmation')[0]['action']);
    }

    private function container(): Container
    {
        $container = $this->app()->getContainer();
        \assert($container instanceof Container);

        return $container;
    }
}
