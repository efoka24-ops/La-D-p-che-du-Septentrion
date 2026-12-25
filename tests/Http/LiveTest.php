<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Newsroom\Live\LiveRefused;
use App\Newsroom\Live\Lives;
use Tests\Support\AppTestCase;

/**
 * T100 (US14, FR-014) : direct écrit dans un fichier JSON statique relu toutes les 15 s,
 * bandeau « En direct » activé par le rédacteur en chef seul, rien avant la V3.
 */
final class LiveTest extends AppTestCase
{
    private string $dir;
    private int $rc;
    private int $sr;
    private int $journaliste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/dds-direct-' . bin2hex(random_bytes(4));
        $this->configure(['FEATURES_V2' => '1', 'FEATURES_V3' => '1', 'LIVE_DIR' => $this->dir]);
        $this->rc = $this->makeUser(['redacteur_en_chef'], 'rc@exemple.test');
        $this->sr = $this->makeUser(['secretaire_redaction'], 'sr@exemple.test');
        $this->journaliste = $this->makeUser(['journaliste'], 'journaliste@exemple.test');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function lives(): Lives
    {
        return $this->service(Lives::class);
    }

    private function user(int $id): \App\Common\Auth\CurrentUser
    {
        return $this->service(Users::class)->current($id);
    }

    private function openLive(): int
    {
        return $this->lives()->open($this->user($this->rc), ['title_fr' => 'Élection à Maroua', 'title_en' => 'Maroua election']);
    }

    /** @return array<string, mixed> */
    private function json(string $name): array
    {
        $file = $this->dir . '/' . $name;
        self::assertFileExists($file);

        return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    private function refused(callable $action, int $code): void
    {
        try {
            $action();
            self::fail('action refusée attendue');
        } catch (LiveRefused $e) {
            self::assertSame($code, $e->getCode(), $e->getMessage());
        }
    }

    public function testEverythingHiddenBeforeV3(): void
    {
        $id = $this->openLive();
        $this->configure(['FEATURES_V2' => '1', 'FEATURES_V3' => '0', 'LIVE_DIR' => $this->dir]);

        self::assertSame(404, $this->get("/direct/$id")->getStatusCode());
        self::assertSame(404, $this->get("/en/live/$id")->getStatusCode());
        self::assertStringNotContainsString('data-live-banner', $this->body($this->get('/')));
        $this->loginAs($this->rc);
        self::assertSame(404, $this->get('/redaction/direct')->getStatusCode());
        self::assertStringNotContainsString('/redaction/direct', $this->body($this->get('/redaction/tableau-de-bord')), 'pas d’entrée de menu');
    }

    // Scénario 1 : une entrée paraît chez les lecteurs en moins de 30 s

    public function testJournalistEntryIsWrittenToStaticJsonRightAway(): void
    {
        $id = $this->openLive();
        $this->lives()->addEntry($this->user($this->journaliste), $id, ['text_fr' => 'Les bureaux de vote ouvrent.', 'text_en' => 'Polling stations open.']);

        $data = $this->json("$id.json");
        self::assertSame('ouvert', $data['status']);
        self::assertSame('Élection à Maroua', $data['title']['fr']);
        self::assertCount(1, $data['entries']);
        self::assertSame('Les bureaux de vote ouvrent.', $data['entries'][0]['text']['fr']);
        self::assertSame('Polling stations open.', $data['entries'][0]['text']['en']);
        self::assertSame('09:00', $data['entries'][0]['time'], 'heure du Cameroun');
        self::assertSame(15, $data['refresh'], 'relu toutes les 15 s');
    }

    public function testPublicPageIsCachedHtmlThatPollsTheStaticFile(): void
    {
        $id = $this->openLive();
        $this->lives()->addEntry($this->user($this->journaliste), $id, ['text_fr' => 'Premiers résultats attendus.', 'text_en' => 'First results expected.']);

        $fr = $this->get("/direct/$id");
        self::assertSame(200, $fr->getStatusCode());
        $html = $this->body($fr);
        self::assertStringContainsString('data-live="/direct/' . $id . '.json"', $html, 'mise à jour par le fichier statique, sans PHP');
        self::assertStringContainsString('Premiers résultats attendus.', $html, 'lisible sans JavaScript');
        self::assertStringContainsString('"@type":"LiveBlogPosting"', $html);
        self::assertStringContainsString('"coverageStartTime"', $html);
        self::assertStringContainsString('/assets/js/site.js', $html);

        $en = $this->body($this->get("/en/live/$id"));
        self::assertStringContainsString('First results expected.', $en);
        self::assertStringContainsString('Maroua election', $en);

        $js = (string) file_get_contents(\App\Kernel::ROOT . '/public/assets/js/site.js');
        self::assertStringContainsString('data-live', $js);
        self::assertStringContainsString('15000', $js);
        self::assertSame(404, $this->get('/direct/999')->getStatusCode());
    }

    // Scénario 2 : bandeau sur toutes les pages, par le rédacteur en chef seul

    public function testBannerOnlyByEditorInChiefUntilWithdrawnOrClosed(): void
    {
        $id = $this->openLive();
        $this->refused(fn () => $this->lives()->setBanner($this->user($this->sr), $id, true), 403);
        $this->refused(fn () => $this->lives()->setBanner($this->user($this->journaliste), $id, true), 403);

        $this->lives()->setBanner($this->user($this->rc), $id, true);
        $banner = $this->json('bandeau.json');
        self::assertTrue($banner['active']);
        self::assertSame("/direct/$id", $banner['url']['fr']);
        self::assertSame("/en/live/$id", $banner['url']['en']);
        self::assertStringContainsString('data-live-banner', $this->body($this->get('/')), 'emplacement sur toutes les pages');

        $this->lives()->setBanner($this->user($this->rc), $id, false);
        self::assertFalse($this->json('bandeau.json')['active'], 'retiré par le rédacteur en chef');

        $this->lives()->setBanner($this->user($this->rc), $id, true);
        $this->lives()->close($this->user($this->sr), $id);
        self::assertFalse($this->json('bandeau.json')['active'], 'fermer le direct retire le bandeau');
        self::assertSame('clos', $this->json("$id.json")['status']);
        $this->refused(fn () => $this->lives()->setBanner($this->user($this->rc), $id, true), 409);
    }

    public function testEntriesAreCleanBilingualCorrectableAndPinnable(): void
    {
        $id = $this->openLive();
        $journaliste = $this->user($this->journaliste);
        $first = $this->lives()->addEntry($journaliste, $id, ['text_fr' => 'Taux <b>record</b><script>alert(1)</script>', 'text_en' => 'Record turnout']);
        $this->clock->advance('+5 minutes');
        $second = $this->lives()->addEntry($journaliste, $id, ['text_fr' => 'Fermeture des bureaux.', 'text_en' => 'Polls close.']);

        $entries = $this->json("$id.json")['entries'];
        self::assertSame($second, $entries[0]['id'], 'la plus récente en premier');
        self::assertSame('Taux record', $entries[1]['text']['fr'], 'texte brut, script retiré');

        $this->refused(fn () => $this->lives()->addEntry($journaliste, $id, ['text_fr' => 'Sans anglais', 'text_en' => '']), 422);
        $this->refused(fn () => $this->lives()->addEntry($journaliste, $id, ['text_fr' => str_repeat('a', 2001), 'text_en' => 'x']), 422);
        $this->refused(fn () => $this->lives()->addEntry($this->user($this->makeUser(['contributeur'], 'contrib@exemple.test')), $id, ['text_fr' => 'a', 'text_en' => 'b']), 403);
        $this->refused(fn () => $this->lives()->addEntry($this->user($this->makeUser(['commercial'], 'com@exemple.test')), $id, ['text_fr' => 'a', 'text_en' => 'b']), 403);
        $this->refused(fn () => $this->lives()->open($journaliste, ['title_fr' => 'Autre', 'title_en' => 'Other']), 403);

        $this->clock->advance('+3 minutes');
        $this->lives()->correctEntry($journaliste, $first, ['text_fr' => 'Taux de participation record.', 'text_en' => 'Record turnout.']);
        $this->lives()->pin($this->user($this->sr), $first, true);
        $entries = $this->json("$id.json")['entries'];
        self::assertSame($first, $entries[0]['id'], 'épinglée en tête');
        self::assertTrue($entries[0]['pinned']);
        self::assertSame('Taux de participation record.', $entries[0]['text']['fr']);
        self::assertSame('09:08', $entries[0]['corrected'], 'mention de correction datée');

        $this->lives()->close($this->user($this->rc), $id);
        $this->refused(fn () => $this->lives()->addEntry($journaliste, $id, ['text_fr' => 'Trop tard', 'text_en' => 'Too late']), 409);
    }

    public function testBackOfficeScreens(): void
    {
        $this->loginAs($this->rc);
        self::assertSame(200, $this->get('/redaction/direct')->getStatusCode());
        $created = $this->submit('/redaction/direct', ['title_fr' => 'Crue du Mayo Tsanaga', 'title_en' => 'Mayo Tsanaga flood']);
        self::assertSame(303, $created->getStatusCode());
        $id = (int) $this->pdo->query('SELECT MAX(id) FROM lives')->fetchColumn();
        self::assertStringContainsString('Crue du Mayo Tsanaga', $this->body($this->get("/redaction/direct/$id")));

        $this->loginAs($this->journaliste);
        $this->submit("/redaction/direct/$id/entrees", ['text_fr' => 'Le pont est fermé.', 'text_en' => 'The bridge is closed.']);
        self::assertSame('Le pont est fermé.', $this->json("$id.json")['entries'][0]['text']['fr']);
        self::assertSame(403, $this->submit("/redaction/direct/$id/bandeau", ['active' => '1'])->getStatusCode());

        $this->loginAs($this->rc);
        $this->submit("/redaction/direct/$id/bandeau", ['active' => '1']);
        self::assertTrue($this->json('bandeau.json')['active']);

        $this->loginAs($this->makeUser(['administrateur'], 'admin@exemple.test'));
        self::assertSame(403, $this->get('/redaction/direct')->getStatusCode());

        $audit = array_column($this->audit(), 'action');
        self::assertContains('direct.ouverture', $audit);
        self::assertContains('direct.entree', $audit);
        self::assertContains('direct.bandeau', $audit);
        foreach ($this->audit('direct.entree') as $row) {
            self::assertStringNotContainsString('pont', (string) $row['fields'], 'jamais le texte');
        }
    }
}
