<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Jobs\Scheduler;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Articles\Status;
use App\Newsroom\Workflow;
use Tests\Support\AppTestCase;

/** T028 et T030 (US3) : toutes les transitions de contracts/workflow.md, publication programmée. */
final class WorkflowTest extends AppTestCase
{
    private int $section;
    private CurrentUser $journaliste;
    private CurrentUser $sr;
    private CurrentUser $sr2;
    private CurrentUser $rc;
    private CurrentUser $dp;
    private Workflow $workflow;
    private Articles $articles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->section = $this->makeSection('Politique', 'Politics');
        $users = $this->service(Users::class);
        $this->journaliste = $users->current($this->makeUser(['journaliste'], sections: [$this->section]));
        $this->sr = $users->current($this->makeUser(['secretaire_redaction']));
        $this->sr2 = $users->current($this->makeUser(['secretaire_redaction']));
        $this->rc = $users->current($this->makeUser(['redacteur_en_chef']));
        $this->dp = $users->current($this->makeUser(['directeur_publication']));
        $this->workflow = $this->service(Workflow::class);
        $this->articles = $this->service(Articles::class);
    }

    public function testFullCircuitFromProposalToPublication(): void
    {
        $id = $this->draft();
        $this->workflow->propose($this->journaliste, $id);
        $this->workflow->startReview($this->sr, $id);
        $this->workflow->markReviewed($this->sr, $id, 'fr');
        $this->workflow->markReviewed($this->sr, $id, 'en');
        $this->workflow->validate($this->sr, $id);
        $this->workflow->publish($this->rc, $id);

        $article = $this->articles->find($id);
        self::assertSame(Status::PUBLIE, $article['status']);
        self::assertSame('2027-01-15 08:00:00', $article['published_at']);
        self::assertSame('2027-01-15 08:00:00', $article['first_published_at']);
        self::assertSame(
            [['brouillon', 'propose'], ['propose', 'relecture'], ['relecture', 'valide'], ['valide', 'publie']],
            array_map(fn ($e) => [$e['from_status'], $e['to_status']], $this->workflow->events($id)),
        );
        self::assertCount(1, $this->audit('article.publication'));
    }

    // Scénarios 1 et 2 : journaliste et secrétaire ne publient pas

    public function testJournalistCanOnlyPropose(): void
    {
        $id = $this->draft();
        $this->refused(fn () => $this->workflow->publish($this->journaliste, $id), 403);
        $this->workflow->propose($this->journaliste, $id);
        $this->refused(fn () => $this->workflow->startReview($this->journaliste, $id), 403);
        $this->refused(fn () => $this->workflow->validate($this->journaliste, $id), 403);
        self::assertNotEmpty($this->audit('article.transition_refusee'), 'toute transition refusée est journalisée');
    }

    public function testSecretaryValidatesButCannotPublish(): void
    {
        $id = $this->inReview();
        $this->refused(fn () => $this->workflow->validateAndPublish($this->sr, $id), 403);
        $this->workflow->validate($this->sr, $id);
        $this->refused(fn () => $this->workflow->publish($this->sr, $id), 403);
        $this->refused(fn () => $this->workflow->schedule($this->sr, $id, '2027-01-16 08:00:00'), 403);
        self::assertSame(Status::VALIDE, $this->stateOf($id));
    }

    // US17 : les deux langues, complètes et relues

    public function testValidationNeedsBothLanguagesCompleteAndReviewed(): void
    {
        $id = $this->draft(withEnglish: false);
        $this->workflow->propose($this->journaliste, $id);
        $this->workflow->startReview($this->sr, $id);
        $this->workflow->markReviewed($this->sr, $id, 'fr');

        $e = $this->refused(fn () => $this->workflow->validate($this->sr, $id), 422);
        self::assertStringContainsString('anglaise', $e->getMessage());
        $this->refused(fn () => $this->workflow->markReviewed($this->sr, $id, 'en'), 422);

        // La version anglaise est rédigée pendant la relecture (US17, scénario 2), par le second secrétaire
        $this->complete($this->sr2, $id, 'en');
        $e = $this->refused(fn () => $this->workflow->validate($this->sr, $id), 422);
        self::assertStringContainsString('non relue', $e->getMessage());

        // Jamais par le rédacteur de la langue
        $this->refused(fn () => $this->workflow->markReviewed($this->sr2, $id, 'en'), 403);
        $this->workflow->markReviewed($this->sr, $id, 'en');
        $this->workflow->validate($this->sr, $id);
        self::assertSame(Status::VALIDE, $this->stateOf($id));
    }

    public function testAnyChangeClearsTheReviewMarkAndSendsBackToReview(): void
    {
        $id = $this->validated();
        $this->articles->save($this->journaliste, $id, 'fr', ['title' => 'Titre corrigé'], false);

        self::assertSame(Status::RELECTURE, $this->stateOf($id));
        self::assertNull($this->articles->translation($id, 'fr')['reviewed_at']);
        self::assertNotNull($this->articles->translation($id, 'en')['reviewed_at'], 'seule la langue modifiée perd sa marque');

        $scheduled = $this->validated();
        $this->workflow->schedule($this->rc, $scheduled, '2027-01-16 07:00:00');
        $this->articles->save($this->sr, $scheduled, 'en', ['lede' => 'New standfirst'], false);
        self::assertSame(Status::RELECTURE, $this->stateOf($scheduled));
        self::assertNull($this->articles->find($scheduled)['scheduled_at']);
    }

    // Scénario 8 : « Valider et publier »

    public function testChiefValidatesAndPublishesWithTwoJournalEntries(): void
    {
        $id = $this->inReview();
        $this->workflow->validateAndPublish($this->rc, $id);

        $events = array_map(fn ($e) => [$e['from_status'], $e['to_status']], $this->workflow->events($id));
        self::assertSame([['relecture', 'valide'], ['valide', 'publie']], array_slice($events, -2));
        self::assertSame(Status::PUBLIE, $this->stateOf($id));
    }

    // Scénario 4 : renvoi motivé

    public function testSendBackNeedsAReasonShownToTheAuthor(): void
    {
        $id = $this->inReview();
        $this->refused(fn () => $this->workflow->sendBack($this->sr, $id, '  '), 422);
        $this->workflow->sendBack($this->sr, $id, 'Sources à recouper avant relecture.');

        $article = $this->articles->find($id);
        self::assertSame(Status::BROUILLON, $article['status']);
        self::assertSame('Sources à recouper avant relecture.', $article['return_reason']);
        self::assertSame('Sources à recouper avant relecture.', $this->workflow->events($id)[2]['reason']);

        $this->loginAs($this->journaliste->id);
        self::assertStringContainsString('Sources à recouper avant relecture.', $this->body($this->get("/redaction/articles/$id")));
        self::assertStringContainsString('Sources à recouper avant relecture.', $this->body($this->get('/redaction/articles?statut=brouillon')));
    }

    // Scénario 5 et directeur de la publication

    public function testUnpublishingNeedsAReasonAndIsOpenToTheDirector(): void
    {
        $id = $this->published();
        $this->refused(fn () => $this->workflow->publish($this->dp, $this->validated()), 403);
        $this->refused(fn () => $this->workflow->unpublish($this->dp, $id, ''), 422);
        $this->refused(fn () => $this->workflow->unpublish($this->sr, $id, 'Erreur grave'), 403);

        $this->workflow->unpublish($this->dp, $id, 'Décision de justice', 'Article retiré à la demande du tribunal.', 'Article withdrawn by court order.');
        $article = $this->articles->find($id);
        self::assertSame(Status::DEPUBLIE, $article['status']);
        self::assertSame('Décision de justice', $article['unpublish_reason']);
        self::assertSame('Article withdrawn by court order.', $article['unpublish_notice_en']);
    }

    // Scénarios 6 et 7 : lots et suppression

    public function testBulkActionsAreLimited(): void
    {
        $draftA = $this->draft();
        $draftB = $this->draft();
        $published = $this->published();
        $validA = $this->validated();
        $validB = $this->validated();

        $e = $this->refused(fn () => $this->workflow->bulk($this->rc, 'publier', [$validA, $validB]), 403);
        self::assertStringContainsString('lot', $e->getMessage());

        $this->refused(fn () => $this->workflow->bulk($this->rc, 'corbeille', [$draftA, $published]), 409);
        self::assertSame(Status::BROUILLON, $this->stateOf($draftA), 'rien n’est fait si un article du lot est refusé');
        self::assertSame(2, $this->workflow->bulk($this->rc, 'corbeille', [$draftA, $draftB]));

        $this->refused(fn () => $this->workflow->bulk($this->rc, 'programmer', [$validA, $published], ['at' => '2027-01-16 08:00:00']), 409);
        $this->refused(fn () => $this->workflow->bulk($this->sr, 'programmer', [$validA, $validB], ['at' => '2027-01-16 08:00:00']), 403);
        self::assertSame(2, $this->workflow->bulk($this->rc, 'programmer', [$validA, $validB], ['at' => '2027-01-16 08:00:00']));
        self::assertSame(Status::PROGRAMME, $this->stateOf($validB));

        $sport = $this->makeSection('Sport', 'Sport');
        self::assertSame(1, $this->workflow->bulk($this->rc, 'rubrique', [$published], ['section_id' => $sport]));
        self::assertSame($sport, (int) $this->articles->find($published)['section_id']);
        $this->refused(fn () => $this->workflow->bulk($this->journaliste, 'rubrique', [$validA], ['section_id' => $sport]), 403);
    }

    public function testPublishedArticleIsNeverTrashed(): void
    {
        $id = $this->published();
        $this->refused(fn () => $this->workflow->trash($this->rc, $id), 409);
        self::assertSame(Status::PUBLIE, $this->stateOf($id));
    }

    public function testTrashKeepsDraftsThirtyDays(): void
    {
        $id = $this->draft();
        $this->workflow->trash($this->journaliste, $id);
        self::assertSame(Status::CORBEILLE, $this->stateOf($id));
        $this->clock->advance('+29 days');
        $this->workflow->restoreFromTrash($this->journaliste, $id);
        self::assertSame(Status::BROUILLON, $this->stateOf($id));

        $this->workflow->trash($this->sr, $id);
        $this->clock->advance('+31 days');
        $this->refused(fn () => $this->workflow->restoreFromTrash($this->sr, $id), 409);
        self::assertSame(1, $this->workflow->purgeTrash());
        self::assertNull($this->articles->find($id));
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM article_translations WHERE article_id = $id")->fetchColumn());
    }

    public function testOnlyTheAuthorOrTheDeskTrashesADraft(): void
    {
        $id = $this->draft();
        $other = $this->service(Users::class)->current($this->makeUser(['journaliste'], sections: [$this->section]));
        $this->refused(fn () => $this->workflow->trash($other, $id), 403);
        $this->workflow->trash($this->rc, $id);
        self::assertSame(Status::CORBEILLE, $this->stateOf($id));
    }

    // Scénario 9 : prioritaire

    public function testPriorityArticlesLeadTheReviewQueue(): void
    {
        $first = $this->draft();
        $urgent = $this->draft();
        $this->articles->save($this->journaliste, $urgent, 'fr', ['priority' => '1'], false);
        $this->workflow->propose($this->journaliste, $first);
        $this->clock->advance('+5 minutes');
        $this->workflow->propose($this->journaliste, $urgent);

        $queue = array_map(fn ($r) => (int) $r['id'], $this->articles->listFor($this->sr, ['status' => Status::PROPOSE]));
        self::assertSame([$urgent, $first], $queue);
    }

    public function testAdminAndCommercialHaveNoTransition(): void
    {
        $id = $this->draft();
        $users = $this->service(Users::class);
        foreach (['administrateur', 'commercial'] as $role) {
            $user = $users->current($this->makeUser([$role]));
            $this->refused(fn () => $this->workflow->propose($user, $id), 403);
            $this->refused(fn () => $this->workflow->unpublish($user, $id, 'motif'), 403);
        }
    }

    public function testCorrectionOfAPublishedArticleKeepsItOnline(): void
    {
        $id = $this->published();
        $this->refused(fn () => $this->articles->save($this->journaliste, $id, 'fr', ['title' => 'Coquille'], false), 403);
        $this->articles->save($this->sr, $id, 'fr', ['title' => 'Coquille corrigée'], false);
        self::assertSame(Status::PUBLIE, $this->stateOf($id));
    }

    // T030 : publication programmée à 1 minute près, cron manqué rattrapé

    public function testScheduledArticleIsPublishedWithinAMinute(): void
    {
        $id = $this->validated();
        $this->refused(fn () => $this->workflow->schedule($this->rc, $id, '2027-01-15 07:00:00'), 422);
        $this->workflow->schedule($this->rc, $id, '2027-01-15 09:00:00');
        self::assertSame(Status::PROGRAMME, $this->stateOf($id));

        $this->clock->freeze('2027-01-15 08:59:30');
        self::assertSame(0, $this->workflow->publishDue());
        $this->clock->freeze('2027-01-15 09:00:20');
        self::assertSame(1, $this->workflow->publishDue());

        $article = $this->articles->find($id);
        self::assertSame(Status::PUBLIE, $article['status']);
        self::assertSame('2027-01-15 09:00:00', $article['published_at']);
        self::assertNull($this->workflow->events($id)[array_key_last($this->workflow->events($id))]['user_id'], 'publié par le système');
    }

    public function testMissedCronRunsAreCaughtUp(): void
    {
        $a = $this->validated();
        $b = $this->validated();
        $this->workflow->schedule($this->rc, $a, '2027-01-15 09:00:00');
        $this->workflow->schedule($this->rc, $b, '2027-01-15 10:00:00');
        $this->clock->freeze('2027-01-15 13:00:00');

        self::assertSame(2, $this->workflow->publishDue());
        self::assertSame('2027-01-15 10:00:00', $this->articles->find($b)['published_at']);
    }

    public function testSchedulerRunsEachTaskAtItsInterval(): void
    {
        $runs = ['minute' => 0, 'nuit' => 0];
        $scheduler = $this->service(Scheduler::class);
        $tasks = [
            ['name' => 'minute', 'every' => 60, 'run' => function () use (&$runs) { $runs['minute']++; }],
            ['name' => 'nuit', 'at' => '03:00', 'run' => function () use (&$runs) { $runs['nuit']++; }],
        ];
        $scheduler->run($tasks);
        $scheduler->run($tasks);
        self::assertSame(1, $runs['minute']);
        $this->clock->advance('+61 seconds');
        $scheduler->run($tasks);
        self::assertSame(2, $runs['minute']);
        self::assertSame(0, $runs['nuit'], '09:00 au Cameroun : la tâche de 3 h attend');

        $this->clock->freeze('2027-01-16 02:01:00'); // 03:01 au Cameroun
        $scheduler->run($tasks);
        $scheduler->run($tasks);
        self::assertSame(1, $runs['nuit']);
    }

    // Outils

    private function draft(bool $withEnglish = true): int
    {
        $id = $this->articles->create($this->journaliste, $this->section);
        $this->complete($this->journaliste, $id, 'fr');
        if ($withEnglish) {
            $this->complete($this->journaliste, $id, 'en');
        }
        $this->articles->release($this->journaliste, $id);

        return $id;
    }

    private function complete(CurrentUser $user, int $id, string $lang): void
    {
        $this->articles->save($user, $id, $lang, [
            'title' => ($lang === 'fr' ? 'Titre ' : 'Title ') . $id,
            'lede' => $lang === 'fr' ? 'Chapeau' : 'Standfirst',
            'blocks' => ['blocks' => [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => $lang === 'fr' ? 'Texte' : 'Text']]]],
        ], false);
        $this->articles->release($user, $id);
    }

    private function inReview(): int
    {
        $id = $this->draft();
        $this->workflow->propose($this->journaliste, $id);
        $this->workflow->startReview($this->sr, $id);
        $this->workflow->markReviewed($this->sr, $id, 'fr');
        $this->workflow->markReviewed($this->sr, $id, 'en');

        return $id;
    }

    private function validated(): int
    {
        $id = $this->inReview();
        $this->workflow->validate($this->sr, $id);

        return $id;
    }

    private function published(): int
    {
        $id = $this->validated();
        $this->workflow->publish($this->rc, $id);

        return $id;
    }

    private function stateOf(int $id): string
    {
        return (string) $this->articles->find($id)['status'];
    }

    private function refused(callable $action, int $code): ArticleRefused
    {
        try {
            $action();
        } catch (ArticleRefused $e) {
            self::assertSame($code, $e->getCode(), $e->getMessage());

            return $e;
        }
        self::fail('Action acceptée alors qu’elle devait être refusée');
    }
}
