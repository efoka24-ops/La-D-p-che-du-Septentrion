<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Briefs\Briefs;
use Tests\Support\AppTestCase;

/** T044 (US16) : 300 caractères, source exigée, texte nettoyé, le journaliste propose, parution sur l'accueil (FR-017, SC-009). */
final class BriefsTest extends AppTestCase
{
    private Briefs $briefs;
    private CurrentUser $sr;
    private CurrentUser $journaliste;

    private const OK = ['text_fr' => 'Le pont de Mora est rouvert à la circulation.', 'text_en' => 'The Mora bridge is open to traffic again.', 'source' => 'Préfecture du Mayo-Sava'];

    protected function setUp(): void
    {
        parent::setUp();
        $users = $this->service(Users::class);
        $this->sr = $users->current($this->makeUser(['secretaire_redaction']));
        $this->journaliste = $users->current($this->makeUser(['journaliste']));
        $this->briefs = $this->service(Briefs::class);
    }

    // Scénario 1 : publication et parution sur l'accueil en moins d'une minute

    public function testPublishedBriefAppearsOnTheHomePage(): void
    {
        $id = $this->briefs->create($this->sr, self::OK);
        $this->briefs->publish($this->sr, $id);

        $home = $this->body($this->get('/'));
        self::assertStringContainsString('Le pont de Mora est rouvert à la circulation.', $home);
        self::assertStringContainsString('Préfecture du Mayo-Sava', $home);
        self::assertStringContainsString('The Mora bridge is open to traffic again.', $this->body($this->get('/en/')));
        self::assertStringContainsString('Le pont de Mora', $this->body($this->get('/fil-info')));
        self::assertStringContainsString('The Mora bridge', $this->body($this->get('/en/news-wire')));

        $delay = $this->briefs->averageDelay();
        self::assertNotNull($delay);
        self::assertLessThan(60, $delay, 'SC-009 : moins de 1 min entre publication et accueil');
    }

    public function testDelayIsMeasuredFromPublicationToFirstHomeDisplay(): void
    {
        $clock = $this->service(Clock::class);
        $clock->freeze('2027-01-10 08:00:00');
        $id = $this->briefs->create($this->sr, self::OK);
        $this->briefs->publish($this->sr, $id);
        $clock->freeze('2027-01-10 08:00:20');
        $this->get('/');
        $clock->freeze('2027-01-10 08:05:00');
        $this->get('/');

        self::assertSame(20, (int) $this->briefs->averageDelay());
    }

    public function testRulesForPublishing(): void
    {
        $this->refused(fn () => $this->briefs->create($this->sr, ['text_fr' => str_repeat('a', 301)] + self::OK), 'plus de 300 caractères');
        self::assertIsInt($this->briefs->create($this->sr, ['text_fr' => str_repeat('é', 300)] + self::OK), '300 caractères, accents compris');

        $draft = $this->briefs->create($this->sr, ['source' => ''] + self::OK);
        $this->refused(fn () => $this->briefs->publish($this->sr, $draft), 'source exigée');

        $noEnglish = $this->briefs->create($this->sr, ['text_en' => ''] + self::OK);
        $this->refused(fn () => $this->briefs->publish($this->sr, $noEnglish), 'texte anglais exigé');
    }

    public function testTextIsCleaned(): void
    {
        $id = $this->briefs->create($this->sr, ['text_fr' => '<b>Pont</b> <script>alert(1)</script>rouvert &amp; sûr', 'source' => '<a href="x">Préfecture</a>'] + self::OK);
        $brief = $this->briefs->find($id);
        self::assertSame('Pont rouvert & sûr', $brief['text_fr']);
        self::assertSame('Préfecture', $brief['source']);
    }

    // Scénario 2 : le journaliste propose seulement

    public function testJournalistCanOnlyPropose(): void
    {
        $id = $this->briefs->create($this->journaliste, self::OK);
        $this->refused(fn () => $this->briefs->publish($this->journaliste, $id), code: 403);
        $this->briefs->propose($this->journaliste, $id);
        self::assertSame('propose', $this->briefs->find($id)['status']);

        $this->briefs->publish($this->sr, $id);
        self::assertSame('publie', $this->briefs->find($id)['status']);
        $this->refused(fn () => $this->briefs->update($this->journaliste, $id, self::OK), 'une brève publiée ne se corrige que par le secrétariat', 403);
    }

    // Scénario 3 : correction et retrait comme pour un article

    public function testCorrectionAndUnpublishing(): void
    {
        $id = $this->briefs->create($this->sr, self::OK);
        $this->briefs->publish($this->sr, $id);

        $this->briefs->update($this->sr, $id, ['text_fr' => 'Le pont de Mora est rouvert aux camions.'] + self::OK);
        $brief = $this->briefs->find($id);
        self::assertSame('publie', $brief['status']);
        self::assertNotNull($brief['corrected_at'], 'correction datée');

        $this->refused(fn () => $this->briefs->unpublish($this->sr, $id, ''), 'motif exigé');
        $this->briefs->unpublish($this->sr, $id, 'Information démentie par la préfecture');
        self::assertSame('depublie', $this->briefs->find($id)['status']);
        self::assertStringNotContainsString('rouvert aux camions', $this->body($this->get('/fil-info')));
        $this->refused(fn () => $this->briefs->trash($this->sr, $id), 'une brève publiée n’est jamais supprimée', 409);
        self::assertNotEmpty($this->audit('breve.depublication'));
    }

    // Scénario 5 : liste à part dans le back-office

    public function testBackOfficeHasItsOwnListAndQuickEntry(): void
    {
        $this->briefs->create($this->sr, self::OK);
        $this->loginAs($this->journaliste->id);
        $page = $this->body($this->get('/redaction/fil-info'));
        self::assertStringContainsString('Le pont de Mora', $page);
        self::assertStringNotContainsString('Le pont de Mora', $this->body($this->get('/redaction/articles')), 'pas dans la liste des articles');
        self::assertStringNotContainsString('name="notify"', $page, 'notification masquée avant la V2');

        $this->assertRedirect('/redaction/fil-info', $this->submit('/redaction/fil-info', ['action' => 'proposer'] + self::OK));
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM briefs WHERE status = 'propose'")->fetchColumn());

        $this->loginAs($this->sr->id);
        self::assertStringContainsString('Délai moyen', $this->body($this->get('/redaction/fil-info')));
        $proposed = (int) $this->pdo->query("SELECT id FROM briefs WHERE status = 'propose'")->fetchColumn();
        $this->assertRedirect('/redaction/fil-info', $this->submit("/redaction/fil-info/$proposed/publier"));
        self::assertSame('publie', $this->briefs->find($proposed)['status']);
    }

    // Scénario 6 : brève express depuis le téléphone

    public function testExpressBriefFromMobile(): void
    {
        $this->loginAs($this->sr->id);
        $mobile = $this->body($this->get('/redaction/mobile'));
        self::assertStringContainsString('Brève express', $mobile);

        $this->assertRedirect('/redaction/mobile', $this->submit('/redaction/fil-info', ['action' => 'publier', 'retour' => 'mobile'] + self::OK));
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM briefs WHERE status = 'publie'")->fetchColumn());

        $this->assertRedirect('/redaction/mobile', $this->submit('/redaction/fil-info', ['action' => 'publier', 'retour' => 'mobile', 'source' => ''] + self::OK));
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM briefs WHERE status = 'publie'")->fetchColumn(), 'mêmes règles que sur ordinateur');
    }

    private function refused(callable $action, string $message = '', int $code = 422): void
    {
        try {
            $action();
            self::fail('Action acceptée : ' . $message);
        } catch (ArticleRefused $e) {
            self::assertSame($code, $e->getCode(), $e->getMessage());
        }
    }
}
