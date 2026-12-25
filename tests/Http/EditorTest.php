<?php

declare(strict_types=1);

namespace Tests\Http;

use Tests\Support\AppTestCase;

/** US2 : rédiger un article (T025 à T027). */
final class EditorTest extends AppTestCase
{
    private int $politique;
    private int $sport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->politique = $this->makeSection('Politique', 'Politics');
        $this->sport = $this->makeSection('Sport', 'Sport');
    }

    public function testJournalistCreatesArticlesOnlyInAuthorisedSections(): void
    {
        $this->loginAs($this->makeUser(['journaliste'], sections: [$this->politique]));

        $form = $this->get('/redaction/articles/nouveau');
        self::assertSame(200, $form->getStatusCode());
        self::assertStringContainsString('Politique', $this->body($form));
        self::assertStringNotContainsString('>Sport<', $this->body($form));

        $created = $this->submit('/redaction/articles', ['section_id' => (string) $this->politique]);
        self::assertRedirect('/redaction/articles/1', $created);
        self::assertSame(403, $this->submit('/redaction/articles', ['section_id' => (string) $this->sport])->getStatusCode());
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM articles')->fetchColumn());
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM article_translations WHERE article_id = 1")->fetchColumn(), 'une ligne par langue');
    }

    public function testAdminAndCommercialHaveNoEditor(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));
        foreach (['administrateur', 'commercial'] as $role) {
            $this->loginAs($this->makeUser([$role]));
            self::assertSame(403, $this->get('/redaction/articles/nouveau')->getStatusCode(), $role);
            self::assertSame(403, $this->get("/redaction/articles/$id")->getStatusCode(), $role);
            self::assertSame(403, $this->get("/redaction/articles/$id/apercu/fr")->getStatusCode(), $role);
        }
    }

    public function testJournalistCannotOpenAnArticleOfAnotherSection(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->sport]), $this->sport);
        $this->loginAs($this->makeUser(['journaliste'], sections: [$this->politique]));

        self::assertSame(403, $this->get("/redaction/articles/$id")->getStatusCode());
        self::assertSame(403, $this->save($id, ['title' => 'Intrusion'])->getStatusCode());
    }

    // Scénario 5 : compteurs ; US17 : deux onglets

    public function testEditorShowsCountersLanguagesAndAutosave(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));
        $html = $this->body($this->get("/redaction/articles/$id"));

        self::assertStringContainsString('data-limit="90"', $html, 'titre : 90 caractères conseillés');
        self::assertStringContainsString('data-limit="160"', $html, 'description : 160 caractères conseillés');
        self::assertStringContainsString('Français', $html);
        self::assertStringContainsString('Anglais', $html);
        self::assertStringContainsString('data-autosave="30"', $html);
        self::assertStringContainsString('/assets/vendor/editorjs/editorjs-2.30.8.js', $html, 'éditeur servi localement');
        self::assertStringContainsString('Surtitre', $html);
    }

    // Scénarios 1 et 2 : brouillon automatique, contenu collé nettoyé

    public function testAutosaveStoresCleanedContent(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));

        $response = $this->save($id, [
            'title' => '<b>Élection</b> à Maroua',
            'lede' => 'Le <i>chapeau</i>',
            'blocks' => json_encode(['blocks' => [
                ['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => '<span style="mso-x">Texte</span><script>alert(1)</script>']],
                ['id' => 'v1', 'type' => 'embed', 'data' => ['url' => 'https://vimeo.com/1234']],
            ]]),
        ]);

        self::assertSame(200, $response->getStatusCode(), $this->body($response));
        $json = json_decode($this->body($response), true);
        self::assertTrue($json['ok']);
        self::assertStringContainsString('YouTube, Facebook ou SoundCloud', $json['rejected'][0]);

        $row = $this->translation($id, 'fr');
        self::assertSame('Élection à Maroua', $row['title']);
        self::assertSame('election-a-maroua', $row['slug']);
        self::assertSame('Le chapeau', $row['lede']);
        self::assertStringNotContainsString('script', $row['blocks']);
        self::assertStringNotContainsString('mso', $row['blocks']);
        self::assertStringNotContainsString('vimeo', $row['blocks']);
        self::assertStringContainsString('"Texte"', $row['blocks']);
        self::assertSame('Texte', $row['body_text']);

        // Rechargé, l'éditeur repart du brouillon enregistré
        self::assertStringContainsString('Élection à Maroua', $this->body($this->get("/redaction/articles/$id")));
    }

    public function testSlugsStayUniquePerLanguage(): void
    {
        $author = $this->makeUser(['journaliste'], sections: [$this->politique]);
        $a = $this->newArticle($author);
        $b = $this->newArticle($author);
        $this->save($a, ['title' => 'Budget 2027']);
        $this->save($b, ['title' => 'Budget 2027']);
        $this->save($b, ['title' => 'Budget 2027', 'lang' => 'en']);

        self::assertSame('budget-2027', $this->translation($a, 'fr')['slug']);
        self::assertSame('budget-2027-2', $this->translation($b, 'fr')['slug']);
        self::assertSame('budget-2027', $this->translation($b, 'en')['slug'], 'les slugs sont propres à chaque langue');
    }

    // Scénario 3 : deux personnes sur le même article

    public function testSecondPersonIsWarnedAndCannotOverwrite(): void
    {
        $first = $this->makeUser(['journaliste'], sections: [$this->politique]);
        $id = $this->newArticle($first);
        $this->get("/redaction/articles/$id");

        $second = $this->makeUser(['secretaire_redaction']);
        $this->loginAs($second);
        $html = $this->body($this->get("/redaction/articles/$id"));
        self::assertStringContainsString('en cours d’édition', $html);
        self::assertStringContainsString($this->nameOf($first), $html);

        $refused = $this->save($id, ['title' => 'Écrasement']);
        self::assertSame(409, $refused->getStatusCode());
        self::assertStringContainsString($this->nameOf($first), json_decode($this->body($refused), true)['message']);

        // Prendre la main : le premier est refusé à son tour
        self::assertSame(200, $this->submit("/redaction/articles/$id/verrou", ['force' => '1'])->getStatusCode());
        self::assertSame(200, $this->save($id, ['title' => 'Repris par le secrétariat'])->getStatusCode());
        $this->loginAs($first);
        self::assertSame(409, $this->save($id, ['title' => 'Ancienne version'])->getStatusCode());
        self::assertSame('Repris par le secrétariat', $this->translation($id, 'fr')['title']);
    }

    public function testLockExpiresWhenTheEditorIsClosed(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));
        $this->get("/redaction/articles/$id");

        $this->loginAs($this->makeUser(['secretaire_redaction']));
        $this->clock->advance('+3 minutes');
        self::assertStringNotContainsString('en cours d’édition', $this->body($this->get("/redaction/articles/$id")));
        self::assertSame(200, $this->save($id, ['title' => 'Relu'])->getStatusCode());
    }

    // Scénario 4 : historique daté, attribué, restaurable

    public function testEveryVersionIsDatedAttributedAndRestorable(): void
    {
        $author = $this->makeUser(['journaliste'], sections: [$this->politique]);
        $id = $this->newArticle($author);
        $this->save($id, ['title' => 'Première version', 'autosave' => '0']);
        $this->clock->advance('+1 hour');
        $this->save($id, ['title' => 'Seconde version', 'autosave' => '0']);

        $history = $this->body($this->get("/redaction/articles/$id/historique"));
        self::assertStringContainsString('15/01/2027 09:00', $history, 'heure du Cameroun');
        self::assertStringContainsString('15/01/2027 10:00', $history);
        self::assertStringContainsString($this->nameOf($author), $history);
        self::assertSame(2, substr_count($history, 'Restaurer'));

        $first = (int) $this->pdo->query("SELECT MIN(id) FROM article_versions WHERE article_id = $id")->fetchColumn();
        self::assertRedirect("/redaction/articles/$id", $this->submit("/redaction/articles/$id/versions/$first/restaurer"));
        self::assertSame('Première version', $this->translation($id, 'fr')['title']);
        self::assertStringContainsString('Restauration de la version du 15/01/2027 09:00', $this->body($this->get("/redaction/articles/$id/historique")));

        // Audit : noms des champs, jamais le texte
        $audit = $this->audit('article.modification');
        self::assertNotEmpty($audit);
        self::assertStringContainsString('fr.title', (string) $audit[0]['fields']);
        foreach ($audit as $line) {
            self::assertStringNotContainsString('version', strtolower((string) $line['fields']));
        }
    }

    public function testAutosavesDoNotFloodTheHistory(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));
        foreach (['un', 'deux', 'trois'] as $i => $title) {
            $this->save($id, ['title' => $title]);
            $this->clock->advance('+30 seconds');
        }
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM article_versions WHERE article_id = $id")->fetchColumn());

        $this->clock->advance('+10 minutes');
        $this->save($id, ['title' => 'quatre']);
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM article_versions WHERE article_id = $id")->fetchColumn());
        self::assertSame('quatre', $this->translation($id, 'fr')['title'], 'le brouillon, lui, est toujours à jour');
    }

    public function testUnchangedSaveCreatesNoVersion(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));
        $this->save($id, ['title' => 'Même titre', 'autosave' => '0']);
        $this->save($id, ['title' => 'Même titre', 'autosave' => '0']);

        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM article_versions WHERE article_id = $id")->fetchColumn());
    }

    // Commentaires internes en marge : jamais publics

    public function testInternalNotesNeverReachThePreview(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));
        $this->save($id, ['title' => 'Enquête', 'blocks' => $this->paragraph('Un témoin raconte.')]);
        $added = $this->submit("/redaction/articles/$id/notes", ['body' => 'Source : M. Abba, ne pas citer', 'block_id' => 'p1', 'lang' => 'fr']);
        self::assertSame(200, $added->getStatusCode());

        self::assertStringContainsString('ne pas citer', $this->body($this->get("/redaction/articles/$id")));
        $preview = $this->body($this->get("/redaction/articles/$id/apercu/fr"));
        self::assertStringContainsString('Un témoin raconte.', $preview);
        self::assertStringNotContainsString('ne pas citer', $preview);
        self::assertStringNotContainsString('M. Abba', $preview);

        $note = (int) $this->pdo->query('SELECT id FROM article_notes')->fetchColumn();
        self::assertSame(200, $this->submit("/redaction/articles/$id/notes/$note/resoudre")->getStatusCode());
        self::assertNotNull($this->pdo->query('SELECT resolved_at FROM article_notes')->fetchColumn());
    }

    public function testPreviewLooksLikeTheReaderPage(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));
        $this->save($id, [
            'kicker' => 'Élections',
            'title' => 'Le calendrier est fixé',
            'lede' => 'Le scrutin aura lieu en octobre.',
            'blocks' => json_encode(['blocks' => [['id' => 'h', 'type' => 'header', 'data' => ['text' => 'Ce qui change', 'level' => 2]]]]),
        ]);
        $response = $this->get("/redaction/articles/$id/apercu/fr");
        $html = $this->body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('noindex', $html);
        self::assertStringContainsString('Aperçu', $html);
        self::assertStringContainsString('<h1 class="headline">Le calendrier est fixé</h1>', $html);
        self::assertStringContainsString('Le scrutin aura lieu en octobre.', $html);
        self::assertStringContainsString('<h2 id="p-h">Ce qui change</h2>', $html);
        self::assertStringContainsString('1 min', $html, 'temps de lecture');
    }

    // Droits d'écriture

    public function testDirectorReadsButCannotEdit(): void
    {
        $id = $this->newArticle($this->makeUser(['journaliste'], sections: [$this->politique]));
        $this->loginAs($this->makeUser(['directeur_publication']));

        $html = $this->body($this->get("/redaction/articles/$id"));
        self::assertStringContainsString('lecture seule', $html);
        self::assertSame(403, $this->save($id, ['title' => 'Non'])->getStatusCode());
        self::assertSame(403, $this->submit("/redaction/articles/$id/notes", ['body' => 'x'])->getStatusCode());
        self::assertSame(200, $this->get("/redaction/articles/$id/apercu/fr")->getStatusCode());
    }

    public function testContributorEditsOnlyOwnPieces(): void
    {
        $opinions = $this->makeSection('Opinions', 'Opinions');
        $a = $this->makeUser(['contributeur'], sections: [$opinions]);
        $b = $this->makeUser(['contributeur'], sections: [$opinions]);
        $id = $this->newArticle($a, $opinions);

        $this->loginAs($b);
        self::assertSame(403, $this->save($id, ['title' => 'Pas à moi'])->getStatusCode());
        $this->loginAs($a);
        self::assertSame(200, $this->save($id, ['title' => 'Ma tribune'])->getStatusCode());
    }

    public function testArticlesListShowsDraftsToTheNewsroom(): void
    {
        $author = $this->makeUser(['journaliste'], sections: [$this->politique]);
        $id = $this->newArticle($author);
        $this->save($id, ['title' => 'Brouillon visible']);

        $this->loginAs($this->makeUser(['redacteur_en_chef']));
        self::assertStringContainsString('Brouillon visible', $this->body($this->get('/redaction/articles')));
        $this->loginAs($this->makeUser(['journaliste'], sections: [$this->sport]));
        self::assertStringNotContainsString('Brouillon visible', $this->body($this->get('/redaction/articles')));
    }

    // Outils

    private function newArticle(int $author, ?int $section = null): int
    {
        $this->loginAs($author);
        $response = $this->submit('/redaction/articles', ['section_id' => (string) ($section ?? $this->politique)]);
        self::assertSame(302, $response->getStatusCode(), $this->body($response));

        return (int) basename($response->getHeaderLine('Location'));
    }

    /** @param array<string, string> $fields */
    private function save(int $id, array $fields): \Psr\Http\Message\ResponseInterface
    {
        return $this->submit("/redaction/articles/$id/enregistrer", $fields + ['lang' => 'fr', 'autosave' => '1']);
    }

    private function paragraph(string $text): string
    {
        return (string) json_encode(['blocks' => [['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => $text]]]]);
    }

    /** @return array<string, mixed> */
    private function translation(int $id, string $lang): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM article_translations WHERE article_id = ? AND lang = ?');
        $stmt->execute([$id, $lang]);

        return $stmt->fetch();
    }

    private function nameOf(int $user): string
    {
        return (string) $this->pdo->query("SELECT name FROM users WHERE id = $user")->fetchColumn();
    }
}
