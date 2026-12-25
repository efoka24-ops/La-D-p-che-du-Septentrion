<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Common\Cache\PageCache;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Briefs\Briefs;
use App\Newsroom\Corrections\Corrections;
use App\Newsroom\Corrections\RightOfReply;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Workflow;
use App\Public\ArticleUrls;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/**
 * T075 (US9, FR-009, FR-022, constitution II) : corrections datées et visibles, dépublication jamais
 * silencieuse (articles et brèves), droit de réponse en texte brut suivi avec son échéance.
 */
final class CorrectionsTest extends AppTestCase
{
    use Publishes;

    private string $cacheDir;
    private int $section;
    private int $rcId;
    private int $srId;
    private int $dpId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheDir = sys_get_temp_dir() . '/dds-corrections-' . bin2hex(random_bytes(4));
        $this->configure(['PAGE_CACHE_DIR' => $this->cacheDir, 'FEATURES_V2' => '1', 'REPLY_DELAY_DAYS' => '3']);
        $this->rcId = $this->makeUser(['redacteur_en_chef'], 'rc@exemple.test');
        $this->srId = $this->makeUser(['secretaire_redaction'], 'sr@exemple.test');
        $this->dpId = $this->makeUser(['directeur_publication'], 'dp@exemple.test');
        $this->section = $this->service(Sections::class)->create($this->service(Users::class)->current($this->rcId), ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $this->clock->freeze('2027-01-10 08:00:00');
    }

    protected function tearDown(): void
    {
        $this->service(PageCache::class)->clear();
        @rmdir($this->cacheDir);
        parent::tearDown();
    }

    // Scénario 1 : mention datée sous l'article

    public function testDatedCorrectionsShowUnderArticleInPageLanguageInOrder(): void
    {
        $id = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $corrections = $this->service(Corrections::class);
        $sr = $this->user($this->srId);
        $corrections->add($sr, 'article', $id, ['kind' => 'correction', 'text_fr' => 'Le prix exact est de 275 FCFA le kilo.', 'text_en' => 'The exact price is 275 CFA francs per kilo.']);
        $this->clock->freeze('2027-01-11 15:30:00');
        $corrections->add($sr, 'article', $id, ['kind' => 'erratum', 'text_fr' => 'Le nom du ministre a été corrigé.', 'text_en' => 'The minister’s name has been corrected.']);

        $fr = $this->body($this->get($this->url($id, 'fr')));
        self::assertStringContainsString('Le prix exact est de 275 FCFA le kilo.', $fr);
        self::assertStringContainsString('10/01/2027', $fr, 'date locale de la correction');
        self::assertStringContainsString('11/01/2027 16:30', $fr, 'heure du Cameroun');
        self::assertStringContainsString('Erratum', $fr);
        self::assertLessThan(strpos($fr, 'Le nom du ministre'), strpos($fr, 'Le prix exact'), 'ordre chronologique');
        self::assertStringNotContainsString('The exact price', $fr, 'seulement la langue de la page');

        $en = $this->body($this->get($this->url($id, 'en')));
        self::assertStringContainsString('The exact price is 275 CFA francs per kilo.', $en);
        self::assertStringNotContainsString('Le prix exact', $en);
    }

    public function testCorrectionClearsTheCachedPage(): void
    {
        $id = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $url = $this->url($id, 'fr');
        $this->get($url);
        $file = $this->cacheDir . $url . '/index.html';
        self::assertFileExists($file, 'page mise en cache');

        $this->service(Corrections::class)->add($this->user($this->srId), 'article', $id, ['kind' => 'mise_a_jour', 'text_fr' => 'Bilan actualisé à 14 h.', 'text_en' => 'Toll updated at 2 pm.']);

        self::assertFileDoesNotExist($file, 'la page se refait avec la mention');
        self::assertStringContainsString('Bilan actualisé à 14 h.', $this->body($this->get($url)));
    }

    public function testOnlyReviewersCorrectPublishedArticlesAndAuditKeepsFieldNamesOnly(): void
    {
        $id = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $corrections = $this->service(Corrections::class);
        $journaliste = $this->user($this->makeUser(['journaliste'], sections: [$this->section]));
        $text = ['kind' => 'correction', 'text_fr' => 'Chiffre corrigé.', 'text_en' => 'Figure corrected.'];

        $this->assertRefused(403, fn () => $corrections->add($journaliste, 'article', $id, $text));
        $this->assertRefused(403, fn () => $corrections->add($this->user($this->dpId), 'article', $id, $text), 'le DP n’écrit pas');
        $draft = $this->service(Articles::class)->create($journaliste, $this->section);
        $this->assertRefused(409, fn () => $corrections->add($this->user($this->srId), 'article', $draft, $text), 'seul un article publié reçoit une mention');
        $this->assertRefused(422, fn () => $corrections->add($this->user($this->srId), 'article', $id, ['kind' => 'correction', 'text_fr' => '', 'text_en' => 'x']));
        $this->assertRefused(422, fn () => $corrections->add($this->user($this->srId), 'article', $id, ['kind' => 'inconnu'] + $text));

        $corrections->add($this->user($this->srId), 'article', $id, ['kind' => 'correction', 'text_fr' => '<b>Chiffre</b> corrigé.', 'text_en' => 'Figure corrected.']);
        $stored = $corrections->forSubject('article', $id, 'fr');
        self::assertSame('Chiffre corrigé.', $stored[0]['text'], 'texte brut');
        $audit = $this->audit('correction.ajout');
        self::assertCount(1, $audit);
        self::assertSame(['kind', 'text_fr', 'text_en'], json_decode((string) $audit[0]['fields'], true));
        self::assertStringNotContainsString('Chiffre', json_encode($audit));

        // Par le back-office : formulaire de la page Corrections de l'article
        $this->loginAs($this->srId);
        self::assertSame(200, $this->get("/redaction/articles/$id/corrections")->getStatusCode());
        $response = $this->submit("/redaction/articles/$id/corrections", ['kind' => 'erratum', 'text_fr' => 'Légende corrigée.', 'text_en' => 'Caption corrected.']);
        self::assertRedirect("/redaction/articles/$id/corrections", $response);
        self::assertCount(2, $corrections->forSubject('article', $id, 'fr'));
        $this->loginAs($journaliste->id);
        self::assertSame(403, $this->submit("/redaction/articles/$id/corrections", $text)->getStatusCode());
    }

    // Constitution II : rien ne disparaît en silence

    public function testWithdrawalIsNeverSilentForArticlesAndBriefs(): void
    {
        $id = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $url = $this->url($id, 'fr');
        $this->service(Workflow::class)->unpublish($this->user($this->rcId), $id, 'Erreur grave sur les chiffres', 'Article retiré : chiffres erronés.');
        $notice = $this->get($url);
        self::assertSame(410, $notice->getStatusCode());
        self::assertStringContainsString('Article retiré : chiffres erronés.', $this->body($notice));

        $briefs = $this->service(Briefs::class);
        $sr = $this->user($this->srId);
        $brief = $briefs->create($sr, ['text_fr' => 'Le pont de Mayo-Tsanaga est rouvert.', 'text_en' => 'The Mayo-Tsanaga bridge has reopened.', 'source' => 'Préfecture']);
        $briefs->publish($sr, $brief);
        $this->service(Corrections::class)->add($sr, 'brief', $brief, ['kind' => 'correction', 'text_fr' => 'Réouverture prévue demain, pas aujourd’hui.', 'text_en' => 'Reopening is tomorrow, not today.']);
        $wire = $this->body($this->get('/fil-info'));
        self::assertStringContainsString('Réouverture prévue demain, pas aujourd’hui.', $wire, 'correction visible sur la brève');

        $this->clock->freeze('2027-01-10 11:00:00');
        $briefs->unpublish($sr, $brief, 'Information non confirmée');
        $wire = $this->body($this->get('/fil-info'));
        self::assertStringNotContainsString('Le pont de Mayo-Tsanaga est rouvert.', $wire, 'le texte retiré ne s’affiche plus');
        self::assertStringContainsString('Brève retirée par la rédaction le 10/01/2027 à 12:00', $wire, 'mais un avis reste à sa place');
        self::assertStringContainsString('News item withdrawn by the newsroom on 10/01/2027 at 12:00', $this->body($this->get('/en/news-wire')));
        self::assertStringNotContainsString('Information non confirmée', $wire, 'le motif interne n’est pas publié');
    }

    // Scénarios 2 et 3 : droit de réponse

    public function testPublicRightOfReplyIsStoredAsPlainTextWithDeadlineAndNotifiesRcAndDp(): void
    {
        $id = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        self::assertSame(200, $this->get('/droit-de-reponse')->getStatusCode());
        $text = "Je conteste ces chiffres.\n<script>alert(1)</script> Voir <a href=\"https://exemple.cm/preuve\">ici</a> et https://exemple.cm/doc";

        $response = $this->submit('/droit-de-reponse', [
            'name' => '<b>Abba</b> Moussa', 'email' => 'abba@exemple.cm', 'phone' => '+237 690 00 00 09',
            'article_url' => 'https://www.exemple.test' . $this->url($id, 'fr'), 'body' => $text, 'consent' => '1',
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Votre demande est enregistrée', $this->body($response));

        $rows = $this->service(RightOfReply::class)->all();
        self::assertCount(1, $rows);
        $reply = $rows[0];
        self::assertSame('Abba Moussa', $reply['requester_name']);
        self::assertSame($id, (int) $reply['article_id'], 'article retrouvé depuis son adresse');
        self::assertStringNotContainsString('<', $reply['body'], 'aucune balise gardée');
        self::assertStringContainsString("Je conteste ces chiffres.\n", $reply['body'], 'retours à la ligne gardés');
        self::assertStringContainsString('https://exemple.cm/doc', $reply['body'], 'le lien reste du texte');
        self::assertSame('recu', $reply['status']);
        self::assertSame('2027-01-10 08:00:00', $reply['received_at']);
        self::assertSame('2027-01-13 08:00:00', $reply['due_at'], 'échéance : 3 jours');
        $recipients = $this->mailer->recipients();
        self::assertContains('rc@exemple.test', $recipients, 'RC prévenu');
        self::assertContains('dp@exemple.test', $recipients, 'DP prévenu');
        self::assertNotContains('sr@exemple.test', $recipients, 'le secrétariat ne tient pas le registre');
        self::assertStringNotContainsString('Je conteste', implode(' ', array_column($this->mailer->messages, 'body')), 'pas de texte dans le courriel');
    }

    public function testRightOfReplyTooLongOrBotIsRefused(): void
    {
        $form = ['name' => 'Abba Moussa', 'email' => 'abba@exemple.cm', 'body' => str_repeat('a', 5001), 'consent' => '1'];
        $response = $this->submit('/droit-de-reponse', $form);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('5 000 caractères', $this->body($response));
        self::assertSame([], $this->service(RightOfReply::class)->all());

        $this->submit('/droit-de-reponse', ['body' => 'Texte', 'site' => 'http://spam.example'] + $form);
        self::assertSame([], $this->service(RightOfReply::class)->all(), 'champ piège rempli : ignoré');

        $this->submit('/droit-de-reponse', ['body' => str_repeat('é', 5000)] + $form);
        self::assertCount(1, $this->service(RightOfReply::class)->all(), '5 000 caractères acceptés');
    }

    public function testPublicFormIsHiddenBeforeV2(): void
    {
        $this->configure(['FEATURES_V2' => '0']);
        self::assertSame(404, $this->get('/droit-de-reponse')->getStatusCode());
        self::assertSame(404, $this->get('/en/right-of-reply')->getStatusCode());
    }

    public function testRegistryIsHandledByRcAndDpAndPublishedReplyShowsUnderArticle(): void
    {
        $id = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $replies = $this->service(RightOfReply::class);
        $rc = $this->user($this->rcId);
        $replyId = $replies->register($rc, ['name' => 'Coopérative de Kaélé', 'email' => '', 'article_id' => (string) $id, 'body' => 'Nos prix sont publics : voir https://exemple.cm/prix', 'channel' => 'courrier']);

        $this->assertRefused(403, fn () => $replies->examine($this->user($this->srId), $replyId));
        $this->loginAs($this->srId);
        self::assertSame(403, $this->get('/redaction/droits-de-reponse')->getStatusCode());
        $this->loginAs($this->makeUser(['administrateur']));
        self::assertSame(403, $this->get('/redaction/droits-de-reponse')->getStatusCode());

        $this->loginAs($this->dpId);
        $list = $this->body($this->get('/redaction/droits-de-reponse'));
        self::assertStringContainsString('Coopérative de Kaélé', $list);
        self::assertStringContainsString('13/01/2027', $list, 'échéance affichée');
        self::assertSame(200, $this->get("/redaction/droits-de-reponse/$replyId")->getStatusCode());
        self::assertRedirect("/redaction/droits-de-reponse/$replyId", $this->submit("/redaction/droits-de-reponse/$replyId/examiner"));
        self::assertSame('en_examen', $replies->find($replyId)['status']);

        $this->loginAs($this->rcId);
        $this->submit("/redaction/droits-de-reponse/$replyId/publier");
        $reply = $replies->find($replyId);
        self::assertSame('publie', $reply['status']);
        self::assertSame($this->rcId, (int) $reply['handled_by']);

        $page = $this->body($this->get($this->url($id, 'fr')));
        self::assertStringContainsString('Droit de réponse', $page);
        self::assertStringContainsString('Coopérative de Kaélé', $page);
        self::assertStringContainsString('https://exemple.cm/prix', $page);
        self::assertStringNotContainsString('href="https://exemple.cm/prix"', $page, 'lien non cliquable');

        $other = $replies->register($rc, ['name' => 'Anonyme', 'email' => '', 'article_id' => (string) $id, 'body' => 'Texte injurieux', 'channel' => 'email']);
        $this->assertRefused(422, fn () => $replies->refuse($rc, $other, 'non'), 'motif exigé');
        $replies->refuse($this->user($this->dpId), $other, 'Propos injurieux, contraires à la loi');
        self::assertSame('refuse', $replies->find($other)['status']);
        self::assertStringNotContainsString('Texte injurieux', $this->body($this->get($this->url($id, 'fr'))));
        foreach ($this->audit() as $row) {
            self::assertStringNotContainsString('Texte injurieux', (string) $row['fields']);
        }
        self::assertNotEmpty($this->audit('droit_reponse.refus'));
    }

    public function testReminderGoesToRcAndDpOnceBeforeDeadline(): void
    {
        $replies = $this->service(RightOfReply::class);
        $replies->register($this->user($this->rcId), ['name' => 'Abba Moussa', 'email' => '', 'article_id' => '', 'body' => 'Réponse', 'channel' => 'courrier']);
        $this->mailer->messages = [];

        $this->clock->freeze('2027-01-11 08:00:00');
        self::assertSame(0, $replies->remindDue(), 'échéance encore loin');
        $this->clock->freeze('2027-01-12 09:00:00');
        self::assertSame(1, $replies->remindDue());
        self::assertSame(['dp@exemple.test', 'rc@exemple.test'], $this->mailer->recipients());
        self::assertSame(0, $replies->remindDue(), 'un seul rappel');
    }

    private function user(int $id): \App\Common\Auth\CurrentUser
    {
        return $this->service(Users::class)->current($id);
    }

    private function url(int $id, string $lang): string
    {
        return $this->service(ArticleUrls::class)->forArticle($id)["article:$id:$lang"];
    }

    private function assertRefused(int $code, callable $action, string $message = ''): void
    {
        try {
            $action();
            self::fail('refus attendu ' . $message);
        } catch (ArticleRefused $e) {
            self::assertSame($code, $e->getCode(), $message . ' : ' . $e->getMessage());
        }
    }
}
