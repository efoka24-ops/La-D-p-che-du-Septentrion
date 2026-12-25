<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Workflow;
use Tests\Support\AppTestCase;

/** US3 par l'interface : boutons du circuit, vue mobile, actions en lot (T032). */
final class WorkflowHttpTest extends AppTestCase
{
    private int $section;
    private int $journaliste;
    private int $sr;
    private int $rc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->section = $this->makeSection('Politique', 'Politics');
        $this->journaliste = $this->makeUser(['journaliste'], sections: [$this->section]);
        $this->sr = $this->makeUser(['secretaire_redaction']);
        $this->rc = $this->makeUser(['redacteur_en_chef']);
    }

    public function testEditorOffersOnlyTheActionsOfTheRole(): void
    {
        $id = $this->inReview();

        $this->loginAs($this->journaliste);
        $html = $this->body($this->get("/redaction/articles/$id"));
        self::assertStringNotContainsString('Valider et publier', $html);
        self::assertStringNotContainsString('circuit/publier', $html);

        $this->loginAs($this->sr);
        $html = $this->body($this->get("/redaction/articles/$id"));
        self::assertStringContainsString('circuit/valider"', $html);
        self::assertStringNotContainsString('Valider et publier', $html);

        $this->loginAs($this->rc);
        $html = $this->body($this->get("/redaction/articles/$id"));
        self::assertStringContainsString('Valider et publier', $html);
        self::assertStringContainsString('Journal du circuit', $html);
    }

    public function testChiefValidatesAndPublishesFromThePhone(): void
    {
        $id = $this->inReview();
        $this->loginAs($this->rc);
        $mobile = $this->body($this->get('/redaction/mobile'));
        self::assertStringContainsString('À valider', $mobile);
        self::assertStringContainsString("/redaction/articles/$id/circuit/valider-publier", $mobile);

        self::assertRedirect('/redaction/mobile', $this->submit("/redaction/articles/$id/circuit/valider-publier", ['retour' => 'mobile']));
        self::assertSame('publie', $this->service(Articles::class)->find($id)['status']);
        self::assertStringContainsString('Rien à valider', $this->body($this->get('/redaction/mobile')));
    }

    public function testRefusedActionIsReportedAndChangesNothing(): void
    {
        $id = $this->inReview();
        $this->loginAs($this->journaliste);
        self::assertRedirect("/redaction/articles/$id", $this->submit("/redaction/articles/$id/circuit/publier"));
        self::assertStringContainsString('pas le droit', $this->body($this->get("/redaction/articles/$id")));
        self::assertSame('relecture', $this->service(Articles::class)->find($id)['status']);

        $this->loginAs($this->journaliste);
        self::assertSame(403, $this->get('/redaction/mobile')->getStatusCode(), 'vue mobile réservée au secrétariat et au rédacteur en chef');
    }

    public function testSchedulingFromTheFormUsesCameroonTime(): void
    {
        $id = $this->inReview();
        $this->service(Workflow::class)->validate($this->user($this->sr), $id);
        $this->loginAs($this->rc);
        $this->submit("/redaction/articles/$id/circuit/programmer", ['le' => '2027-01-16T07:30']);

        self::assertSame('2027-01-16 06:30:00', $this->service(Articles::class)->find($id)['scheduled_at']);
        self::assertStringContainsString('Parution le 16/01/2027 07:30', $this->body($this->get('/redaction/articles?statut=programme')));
    }

    public function testBulkPublicationIsRefusedFromTheList(): void
    {
        $id = $this->inReview();
        $this->loginAs($this->rc);
        $response = $this->submit('/redaction/articles/lot', ['action' => 'publier', 'ids' => [(string) $id], 'retour' => 'https://mal.example/']);

        self::assertRedirect('/redaction/articles', $response, 'retour limité aux pages internes');
        self::assertStringContainsString('en lot', $this->body($this->get('/redaction/articles')));
        self::assertSame('relecture', $this->service(Articles::class)->find($id)['status']);
    }

    public function testBulkTrashOfDrafts(): void
    {
        $a = $this->draft();
        $b = $this->draft();
        $this->loginAs($this->journaliste);
        $this->submit('/redaction/articles/lot', ['action' => 'corbeille', 'ids' => [(string) $a, (string) $b], 'retour' => '/redaction/articles?statut=brouillon']);

        self::assertSame('corbeille', $this->service(Articles::class)->find($b)['status']);
        self::assertStringContainsString('2 article(s) traité(s).', $this->body($this->get('/redaction/articles?statut=corbeille')));
    }

    private function user(int $id): \App\Common\Auth\CurrentUser
    {
        return $this->service(Users::class)->current($id);
    }

    private function draft(): int
    {
        $articles = $this->service(Articles::class);
        $author = $this->user($this->journaliste);
        $id = $articles->create($author, $this->section);
        foreach (['fr', 'en'] as $lang) {
            $articles->save($author, $id, $lang, ['title' => "Titre $lang $id", 'lede' => 'Chapeau', 'blocks' => ['blocks' => [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Texte']]]]], false);
        }
        $articles->release($author, $id);

        return $id;
    }

    private function inReview(): int
    {
        $id = $this->draft();
        $workflow = $this->service(Workflow::class);
        $workflow->propose($this->user($this->journaliste), $id);
        $workflow->startReview($this->user($this->sr), $id);
        $workflow->markReviewed($this->user($this->sr), $id, 'fr');
        $workflow->markReviewed($this->user($this->sr), $id, 'en');

        return $id;
    }
}
