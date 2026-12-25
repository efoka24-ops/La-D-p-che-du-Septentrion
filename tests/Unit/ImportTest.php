<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Jobs\Queue;
use App\Common\Jobs\Worker;
use App\Import\ImageFetcher;
use App\Import\Reprise;
use App\Import\WxrReader;
use App\Kernel;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Articles\Status;
use App\Newsroom\Sections\Sections;
use App\Public\Metrics\Audience;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/**
 * T067 (US18, FR-025, SC-012) : reprise des contenus existants. Rien n'est visible avant « vérifié »
 * et la mise en ligne du lot ; relance sans doublon ; dates, auteurs, rubriques et images d'origine.
 */
final class ImportTest extends AppTestCase
{
    use Publishes;

    private string $dir;
    private int $economie;
    private int $politique;
    private CurrentUser $rc;
    private CurrentUser $sr;
    private CurrentUser $dp;
    private CurrentUser $journaliste;
    /** @var array<string, string> adresse => fichier image servi par le faux téléchargeur */
    private array $images = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/dds-import-' . bin2hex(random_bytes(4));
        foreach (['imports', 'originaux', 'public', 'sources'] as $sub) {
            mkdir("$this->dir/$sub", 0777, true);
        }
        $this->configure([
            'IMPORT_DIR' => "$this->dir/imports",
            'MEDIA_STORAGE_DIR' => "$this->dir/originaux",
            'MEDIA_PUBLIC_DIR' => "$this->dir/public",
        ]);
        $images = &$this->images;
        $this->overrides[ImageFetcher::class] = new class ($images) implements ImageFetcher {
            /** @param array<string, string> $images */
            public function __construct(private array &$images)
            {
            }

            public function fetch(string $url): ?string
            {
                if (!isset($this->images[$url])) {
                    return null;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'dds-img');
                copy($this->images[$url], $tmp);

                return $tmp;
            }
        };
        $users = $this->service(Users::class);
        $this->rc = $users->current($this->makeUser(['redacteur_en_chef']));
        $this->sr = $users->current($this->makeUser(['secretaire_redaction']));
        $this->dp = $users->current($this->makeUser(['directeur_publication']));
        $sections = $this->service(Sections::class);
        $this->economie = $sections->create($this->rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $this->politique = $sections->create($this->rc, ['name_fr' => 'Politique', 'name_en' => 'Politics']);
        $this->journaliste = $users->current($this->makeUser(['journaliste'], sections: [$this->economie]));
        $this->images['https://ancien.example.cm/wp-content/uploads/coton.jpg'] = $this->jpeg('coton');
        $this->images['https://ancien.example.cm/wp-content/uploads/marche.jpg'] = $this->jpeg('marche');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    // Scénario 1 : articles « à vérifier », invisibles, nettoyés, avec leurs données d'origine

    public function testImportCreatesHiddenArticlesToVerifyWithOriginalData(): void
    {
        $batch = $this->launch([$this->cotton(), $this->market()], credit: 'Archives La Dépêche du Septentrion');
        $this->runJobs();

        $id = $this->articleFor('wp-101');
        $article = $this->service(Articles::class)->find($id);
        self::assertSame(Status::A_VERIFIER, $article['status']);
        self::assertSame('repris', $article['origin']);
        self::assertSame($batch, (int) $article['import_batch_id']);
        self::assertSame('2019-05-12 09:30:00', $article['original_published_at'], 'date d’origine gardée (UTC)');
        self::assertNull($article['first_published_at']);
        self::assertSame($this->economie, (int) $article['section_id'], 'rubrique d’origine reconnue');
        self::assertSame(1, (int) $article['paid']);

        $fr = $this->service(Articles::class)->translation($id, 'fr');
        self::assertSame('Le coton du Nord retrouve des couleurs', $fr['title']);
        self::assertSame('le-coton-du-nord-retrouve-des-couleurs', $fr['slug']);
        self::assertSame('La campagne 2019 s’annonce meilleure.', $fr['lede']);
        $blocks = json_decode((string) $fr['blocks'], true)['blocks'];
        $json = (string) $fr['blocks'];
        self::assertStringNotContainsString('script', $json, 'scripts retirés');
        self::assertStringNotContainsString('iframe', $json);
        self::assertStringNotContainsString('color:red', $json, 'styles retirés comme dans un texte collé');
        self::assertStringNotContainsString('onclick', $json);
        self::assertSame(['paragraph', 'header', 'list', 'image', 'quote', 'paragraph'], array_column($blocks, 'type'));
        self::assertSame('Les producteurs de <strong>Garoua</strong> sont confiants.', $blocks[0]['data']['text']);
        self::assertSame(4, $blocks[1]['data']['level'], 'h5 ramené au niveau autorisé le plus proche');
        self::assertStringContainsString('Fin du texte.', (string) $fr['body_text'], 'texte brut pour la recherche');

        $en = $this->service(Articles::class)->translation($id, 'en');
        self::assertSame('', $en['title'], 'pas de traduction inventée');
        self::assertNull($en['slug']);

        // Auteur, mots-clés, images avec leur légende et le crédit par défaut du lot
        $authors = $this->pdo->query("SELECT au.name FROM article_authors aa JOIN authors au ON au.id = aa.author_id WHERE aa.article_id = $id")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['Aïssatou Bello'], $authors);
        $tags = $this->pdo->query("SELECT t.name_fr FROM article_tags at JOIN tags t ON t.id = at.tag_id WHERE at.article_id = $id ORDER BY t.name_fr")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['Agriculture', 'Coton'], $tags);
        $hero = $this->pdo->query('SELECT * FROM media WHERE id = ' . (int) $article['hero_media_id'])->fetch();
        self::assertSame('Champ de coton à Pitoa', $hero['caption_fr']);
        self::assertSame('Champ de coton à Pitoa', $hero['alt_fr'], 'le texte alternatif reprend la légende d’origine');
        self::assertSame('Archives La Dépêche du Septentrion', $hero['credit'], 'crédit par défaut du lot');
        $body = $this->pdo->query('SELECT * FROM media WHERE id = ' . (int) $blocks[3]['data']['media_id'])->fetch();
        self::assertSame('Photo X. Ndjidda', $body['credit'], 'un crédit d’origine est gardé');
        self::assertSame('Le marché de Maroua', $body['alt_fr']);

        // Rien de visible : page, rubrique, recherche, plans de site
        $url = '/economie/le-coton-du-nord-retrouve-des-couleurs';
        self::assertSame(404, $this->get($url)->getStatusCode());
        self::assertStringNotContainsString('coton du Nord', $this->body($this->get('/economie')));
        self::assertStringNotContainsString('coton du Nord', $this->body($this->get('/recherche?q=coton')));
        self::assertStringNotContainsString('le-coton-du-nord', $this->body($this->get('/sitemap.xml')));

        // Le second élément n'a pas de rubrique connue : rubrique par défaut du lot
        self::assertSame($this->politique, (int) $this->service(Articles::class)->find($this->articleFor('wp-102'))['section_id']);

        // Journal : le lancement et le crédit, sans texte d'article
        $log = $this->audit('reprise.lancement');
        self::assertCount(1, $log);
        self::assertSame(['source', 'default_credit'], json_decode((string) $log[0]['fields'], true));
        foreach ($this->audit() as $row) {
            self::assertStringNotContainsString('producteurs', (string) $row['fields']);
        }
    }

    // Scénario 7 : relance sans doublon

    public function testRelaunchingAnImportDoesNotDuplicateArticles(): void
    {
        $items = [$this->cotton(), $this->market()];
        $first = $this->launch($items);
        $this->runJobs();
        $second = $this->launch($items);
        $this->runJobs();

        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE origin = 'repris'")->fetchColumn());
        $reprise = $this->service(Reprise::class);
        $stats = $reprise->batch($second);
        self::assertSame(0, $stats['imported']);
        self::assertSame(2, $stats['skipped']);
        self::assertSame('termine', $stats['status']);
        self::assertSame(2, $reprise->batch($first)['imported']);

        // Le même lot relancé (job rejoué) ne crée rien non plus
        $this->service(Queue::class)->push('reprise.importer', ['batch_id' => $first]);
        $this->pdo->exec("UPDATE import_batches SET status = 'en_cours', cursor_position = 0 WHERE id = $first");
        $this->runJobs();
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE origin = 'repris'")->fetchColumn());
    }

    // Scénario 10 : en tâche de fond, par paquets de 200, reprise après arrêt

    public function testImportRunsInBackgroundByPacketsAndResumesAfterStop(): void
    {
        $items = [];
        for ($i = 1; $i <= 450; $i++) {
            $items[] = ['id' => "n-$i", 'title' => "Brève d'archive numéro $i", 'lede' => "Résumé $i.", 'html' => "<p>Texte $i.</p>", 'date' => '2018-03-01T10:00:00+01:00', 'section' => 'Économie'];
        }
        $batch = $this->launch($items);
        $reprise = $this->service(Reprise::class);
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE origin = 'repris'")->fetchColumn(), 'rien avant le passage du cron');

        $queue = $this->service(Queue::class);
        $worker = new Worker($queue, (require Kernel::ROOT . '/app/jobs.php')($this->app()->getContainer()));
        $worker->run('default', 50.0, 1);
        self::assertSame(200, $reprise->batch($batch)['imported'], 'un paquet de 200 par passage');
        self::assertSame(200, $reprise->batch($batch)['cursor_position']);
        self::assertSame('en_cours', $reprise->batch($batch)['status']);
        self::assertSame(1, $queue->pending(), 'la suite est remise dans la file');

        // Arrêt brutal au milieu d'un paquet : l'avancement enregistré est en retard sur la base
        $this->pdo->exec("UPDATE import_batches SET cursor_position = 150 WHERE id = $batch");
        $this->runJobs();
        $stats = $reprise->batch($batch);
        self::assertSame(450, $stats['imported']);
        self::assertSame('termine', $stats['status']);
        self::assertSame(450, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE origin = 'repris'")->fetchColumn(), 'pas de doublon après la reprise');
        self::assertSame('2018-03-01 09:00:00', $this->pdo->query("SELECT original_published_at FROM articles WHERE source_key = 'n-7'")->fetchColumn());
    }

    public function testInvalidEntriesAreReportedAsImportErrors(): void
    {
        $batch = $this->launch([$this->cotton(), ['id' => 'wp-200', 'title' => '', 'html' => '<p>Sans titre</p>'], 'pas du JSON']);
        $this->runJobs();
        $stats = $this->service(Reprise::class)->batch($batch);
        self::assertSame(1, $stats['imported']);
        self::assertSame(2, $stats['errors']);
        $errors = $this->service(Reprise::class)->errors($batch);
        self::assertCount(2, $errors);
        self::assertStringContainsString('Titre manquant', $errors[0]['error']);
    }

    // Scénarios 2 et 9 : vérification un par un, renvoi motivé, retour « à vérifier » après correction

    public function testEachArticleIsVerifiedOrReturnedWithAReason(): void
    {
        $this->launch([$this->cotton()], credit: 'Archives');
        $this->runJobs();
        $id = $this->articleFor('wp-101');
        $reprise = $this->service(Reprise::class);

        foreach ([$this->journaliste, $this->dp] as $user) {
            try {
                $reprise->verify($user, $id);
                self::fail('seuls le secrétariat et le rédacteur en chef vérifient');
            } catch (ArticleRefused $e) {
                self::assertSame(403, $e->getCode());
            }
        }
        try {
            $reprise->sendBack($this->sr, $id, 'non');
            self::fail('motif exigé');
        } catch (ArticleRefused $e) {
            self::assertSame(422, $e->getCode());
        }
        $reprise->sendBack($this->sr, $id, 'Date à contrôler avec les archives papier');
        $article = $this->service(Articles::class)->find($id);
        self::assertSame(Status::RENVOYE, $article['status']);
        self::assertSame('Date à contrôler avec les archives papier', $article['return_reason']);

        // Corrigé par un journaliste de la rubrique : il revient « à vérifier »
        $articles = $this->service(Articles::class);
        $articles->save($this->journaliste, $id, 'fr', ['lede' => 'La campagne 2019 s’annonce bien meilleure.'], false);
        $articles->release($this->journaliste, $id);
        self::assertSame(Status::A_VERIFIER, $articles->find($id)['status']);

        $reprise->verify($this->sr, $id);
        self::assertSame(Status::VERIFIE, $articles->find($id)['status']);
        $events = $this->pdo->query("SELECT from_status, to_status, user_id, reason FROM workflow_events WHERE subject_type = 'article' AND subject_id = $id ORDER BY id")->fetchAll();
        self::assertSame(['a_verifier', 'renvoye'], [$events[1]['from_status'], $events[1]['to_status']]);
        self::assertSame(['a_verifier', 'verifie'], [end($events)['from_status'], end($events)['to_status']]);
        self::assertSame($this->sr->id, (int) end($events)['user_id'], 'chaque décision est tracée');
        self::assertCount(1, $this->audit('article.verification'));
        self::assertCount(1, $this->audit('article.renvoi_reprise'));
    }

    public function testBlockingProblemPreventsVerification(): void
    {
        // Image sans légende ni crédit, lot sans crédit par défaut : « Marquer vérifié » est bloqué
        $item = $this->cotton();
        $item['image_caption'] = '';
        $this->launch([$item]);
        $this->runJobs();
        $id = $this->articleFor('wp-101');
        $reprise = $this->service(Reprise::class);
        $problems = $reprise->problems($id);
        self::assertNotEmpty($problems);
        self::assertStringContainsString('crédit manquant', implode(' ', $problems));
        try {
            $reprise->verify($this->sr, $id);
            self::fail('point bloquant');
        } catch (ArticleRefused $e) {
            self::assertSame(422, $e->getCode());
        }
        self::assertSame(Status::A_VERIFIER, $this->service(Articles::class)->find($id)['status']);
    }

    // Scénario 8 : crédit par défaut fixé par le rédacteur en chef, journalisé

    public function testDefaultCreditAppliesToImagesWithoutCreditAndIsAudited(): void
    {
        $batch = $this->launch([$this->cotton()]);
        $this->runJobs();
        $id = $this->articleFor('wp-101');
        $reprise = $this->service(Reprise::class);
        $heroId = (int) $this->service(Articles::class)->find($id)['hero_media_id'];
        self::assertSame('', $this->pdo->query("SELECT credit FROM media WHERE id = $heroId")->fetchColumn());

        try {
            $reprise->setCredit($this->sr, $batch, 'Archives');
            self::fail('crédit par défaut réservé au rédacteur en chef');
        } catch (ArticleRefused $e) {
            self::assertSame(403, $e->getCode());
        }
        self::assertSame(1, $reprise->setCredit($this->rc, $batch, 'Archives La Dépêche du Septentrion'));
        self::assertSame('Archives La Dépêche du Septentrion', $this->pdo->query("SELECT credit FROM media WHERE id = $heroId")->fetchColumn());
        self::assertSame('Photo X. Ndjidda', $this->pdo->query("SELECT credit FROM media WHERE alt_fr = 'Le marché de Maroua'")->fetchColumn(), 'un crédit existant n’est pas écrasé');
        $log = $this->audit('reprise.credit');
        self::assertCount(1, $log);
        self::assertSame(['default_credit'], json_decode((string) $log[0]['fields'], true));
        self::assertSame([], $reprise->problems($id));
    }

    // Scénario 3 : mise en ligne par lot des seuls vérifiés, à leur date d'origine, hors des nouveautés

    public function testBatchPublicationShowsOnlyVerifiedArticlesAtTheirOriginalDate(): void
    {
        $third = $this->cotton();
        $third['id'] = 'wp-103';
        $third['title'] = 'La foire de Ngaoundéré';
        $third['url'] = 'https://ancien.example.cm/2019/06/foire/';
        $batch = $this->launch([$this->cotton(), $this->market(), $third], credit: 'Archives');
        $this->runJobs();
        $reprise = $this->service(Reprise::class);
        $cotton = $this->articleFor('wp-101');
        $market = $this->articleFor('wp-102');
        $fair = $this->articleFor('wp-103');
        $reprise->verify($this->sr, $cotton);
        $reprise->sendBack($this->sr, $fair, 'Photo à remplacer, droits inconnus');

        foreach ([$this->sr, $this->dp] as $user) {
            try {
                $reprise->publishBatch($user, $batch);
                self::fail('mise en ligne réservée au rédacteur en chef');
            } catch (ArticleRefused $e) {
                self::assertSame(403, $e->getCode());
            }
        }
        $native = $this->publishedIn($this->economie, 'Article du jour', 'Story of the day');
        self::assertSame(1, $reprise->publishBatch($this->rc, $batch));

        $articles = $this->service(Articles::class);
        self::assertSame(Status::PUBLIE, $articles->find($cotton)['status']);
        self::assertSame(Status::A_VERIFIER, $articles->find($market)['status']);
        self::assertSame(Status::RENVOYE, $articles->find($fair)['status']);
        self::assertSame('2019-05-12 09:30:00', $articles->find($cotton)['first_published_at'], 'paraît à sa date d’origine');
        $this->assertSame(1, $reprise->batch($batch)['online']);
        self::assertCount(1, $this->audit('reprise.mise_en_ligne'));

        $page = $this->get('/economie/le-coton-du-nord-retrouve-des-couleurs');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('12/05/2019', $this->body($page));
        self::assertSame(404, $this->get('/politique/' . $articles->translation($market, 'fr')['slug'])->getStatusCode());

        // Hors des nouveautés, des plus lus, du RSS et du plan de site d'actualité
        $section = $this->body($this->get('/economie'));
        self::assertLessThan(strpos($section, 'coton du Nord'), strpos($section, 'Article du jour'), 'les nouveautés d’abord : l’article repris est à sa date');
        self::assertStringNotContainsString('coton du Nord', $this->body($this->get('/rss.xml')));
        $this->clock->freeze('2019-05-13 08:00:00'); // même un plan de site d'actualité « à la date » l'ignore
        self::assertStringNotContainsString('le-coton-du-nord', $this->body($this->get('/sitemap-news.xml')));
        $this->clock->freeze('2027-01-15 08:00:00');
        $this->pdo->prepare('INSERT INTO page_views_hourly (article_id, hour, source, mobile, views, completes) VALUES (?, ?, ?, 0, ?, 0)')->execute([$cotton, '2027-01-15 07:00:00', 'direct', 500]);
        $this->pdo->prepare('INSERT INTO page_views_hourly (article_id, hour, source, mobile, views, completes) VALUES (?, ?, ?, 0, ?, 0)')->execute([$native, '2027-01-15 07:00:00', 'direct', 3]);
        $this->service(Audience::class)->refreshMostRead();
        self::assertSame([$native], array_map('intval', $this->pdo->query('SELECT article_id FROM most_read')->fetchAll(\PDO::FETCH_COLUMN)));

        // Présent dans le plan de site général et la recherche
        self::assertStringContainsString('/economie/le-coton-du-nord-retrouve-des-couleurs', $this->body($this->get('/sitemap.xml')));
        self::assertStringContainsString('coton du Nord', $this->body($this->get('/recherche?q=coton')));
    }

    // Scénario 6 : ancienne adresse redirigée

    public function testOldAddressRedirectsToThePublishedArticle(): void
    {
        $batch = $this->launch([$this->cotton()], credit: 'Archives');
        $this->runJobs();
        $reprise = $this->service(Reprise::class);
        self::assertSame(404, $this->get('/2019/05/12/coton-nord/')->getStatusCode(), 'pas de redirection vers un article non vérifié');
        $reprise->verify($this->sr, $this->articleFor('wp-101'));
        $reprise->publishBatch($this->rc, $batch);

        $response = $this->get('/2019/05/12/coton-nord/');
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/economie/le-coton-du-nord-retrouve-des-couleurs', $response->getHeaderLine('Location'));
    }

    // Scénario 5 : page anglaise d'un article disponible en français seulement

    public function testEnglishPageOfAFrenchOnlyArticleIsANoindexNotice(): void
    {
        $batch = $this->launch([$this->cotton()], credit: 'Archives');
        $this->runJobs();
        $reprise = $this->service(Reprise::class);
        $reprise->verify($this->sr, $this->articleFor('wp-101'));
        $reprise->publishBatch($this->rc, $batch);

        $fr = $this->body($this->get('/economie/le-coton-du-nord-retrouve-des-couleurs'));
        self::assertStringContainsString('hreflang="fr"', $fr);
        self::assertStringNotContainsString('<link rel="alternate" hreflang="en"', $fr, 'pas de hreflang vers une page non traduite');
        self::assertStringContainsString('href="/en/economy/le-coton-du-nord-retrouve-des-couleurs"', $fr, 'la bascule de langue mène à l’avis');

        $response = $this->get('/en/economy/le-coton-du-nord-retrouve-des-couleurs');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('noindex', $response->getHeaderLine('X-Robots-Tag'));
        $en = $this->body($response);
        self::assertStringContainsString('Article available in French only', $en);
        self::assertStringContainsString('<meta name="robots" content="noindex', $en);
        self::assertStringNotContainsString('<link rel="alternate"', $en, 'page non déclarée en hreflang');
        self::assertStringContainsString('href="/economie/le-coton-du-nord-retrouve-des-couleurs"', $en);
        self::assertStringNotContainsString('le-coton-du-nord', $this->body($this->get('/en/rss.xml')));
    }

    // Lecteur WordPress (WXR)

    public function testWordPressExportReaderKeepsPublishedPostsWithTheirAttachments(): void
    {
        $path = "$this->dir/sources/export.xml";
        file_put_contents($path, $this->wxr());
        $items = iterator_to_array((new WxrReader())->items($path), false);

        self::assertCount(2, $items, 'brouillons, pages et pièces jointes ignorés');
        [$first, $second] = $items;
        self::assertSame('wp-12', $first->id);
        self::assertSame('Élection municipale à Maroua', $first->title);
        self::assertSame('https://ancien.example.cm/2018/02/election-maroua/', $first->url);
        self::assertSame('2018-02-03 07:15:00', $first->date);
        self::assertSame('Moussa Hamadou', $first->author, 'nom affiché de l’auteur, pas son identifiant');
        self::assertSame('Politique', $first->section);
        self::assertSame(['Maroua', 'Élections'], $first->tags);
        self::assertSame('https://ancien.example.cm/wp-content/uploads/urne.jpg', $first->image);
        self::assertSame('Bureau de vote', $first->imageCaption);
        self::assertStringContainsString('<p>Le scrutin', $first->html);
        self::assertSame('Le résumé', $first->lede);
        self::assertSame('wp-14', $second->id);
        self::assertNull($second->image);
    }

    // ---------- Aides ----------

    /** @param list<array<string, mixed>|string> $items */
    private function launch(array $items, string $credit = ''): int
    {
        $path = "$this->dir/sources/lot-" . bin2hex(random_bytes(3)) . '.jsonl';
        file_put_contents($path, implode("\n", array_map(fn ($i) => is_string($i) ? $i : json_encode($i, JSON_UNESCAPED_UNICODE), $items)) . "\n");

        return $this->service(Reprise::class)->launch($this->rc, $path, 'lot.jsonl', [
            'source' => 'ancien-site',
            'default_credit' => $credit,
            'section_id' => $this->politique,
        ]);
    }

    private function runJobs(): void
    {
        $worker = new Worker($this->service(Queue::class), (require Kernel::ROOT . '/app/jobs.php')($this->app()->getContainer()));
        $worker->run('default', 50.0, 100);
    }

    private function articleFor(string $sourceId): int
    {
        $stmt = $this->pdo->prepare('SELECT article_id FROM import_items WHERE source_id = ?');
        $stmt->execute([$sourceId]);

        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function cotton(): array
    {
        return [
            'id' => 'wp-101',
            'url' => 'https://ancien.example.cm/2019/05/12/coton-nord/',
            'title' => 'Le coton du Nord retrouve des couleurs',
            'lede' => 'La campagne 2019 s’annonce meilleure.',
            'html' => '<p style="color:red" onclick="alert(1)">Les producteurs de <strong>Garoua</strong> sont confiants.</p>'
                . '<script>alert("x")</script><h5>Des prix en hausse</h5><ul><li>Pitoa</li><li>Touboro</li></ul>'
                . '<figure><img src="/wp-content/uploads/marche.jpg" alt=""><figcaption>Le marché de Maroua</figcaption><span class="credit">Photo X. Ndjidda</span></figure>'
                . '<iframe src="https://pub.example.com"></iframe><blockquote>« Une bonne année »</blockquote>Fin du texte.',
            'date' => '2019-05-12T10:30:00+01:00',
            'author' => 'Aïssatou Bello',
            'section' => 'Économie',
            'tags' => ['Coton', 'Agriculture'],
            'image' => 'https://ancien.example.cm/wp-content/uploads/coton.jpg',
            'image_caption' => 'Champ de coton à Pitoa',
            'image_credit' => '',
            'paid' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function market(): array
    {
        return [
            'id' => 'wp-102',
            'title' => 'Le marché de bétail de Maroua',
            'html' => '<p>Les éleveurs se plaignent des prix.</p>',
            'date' => '2019-04-01 08:00:00',
            'section' => 'Rubrique disparue',
        ];
    }

    private function jpeg(string $name): string
    {
        $img = imagecreatetruecolor(800, 533);
        imagefilledrectangle($img, 0, 0, 800, 533, imagecolorallocate($img, strlen($name) * 20, 90, 40));
        $path = "$this->dir/sources/$name.jpg";
        imagejpeg($img, $path, 85);

        return $path;
    }

    private function wxr(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
  <title>Ancien site</title>
  <wp:base_site_url>https://ancien.example.cm</wp:base_site_url>
  <wp:author><wp:author_login><![CDATA[moussa]]></wp:author_login><wp:author_display_name><![CDATA[Moussa Hamadou]]></wp:author_display_name></wp:author>
  <item>
    <title>Élection municipale à Maroua</title>
    <link>https://ancien.example.cm/2018/02/election-maroua/</link>
    <dc:creator><![CDATA[moussa]]></dc:creator>
    <content:encoded><![CDATA[<p>Le scrutin s'est déroulé dans le calme.</p>]]></content:encoded>
    <excerpt:encoded><![CDATA[Le résumé]]></excerpt:encoded>
    <wp:post_id>12</wp:post_id>
    <wp:post_date_gmt>2018-02-03 07:15:00</wp:post_date_gmt>
    <wp:status>publish</wp:status>
    <wp:post_type>post</wp:post_type>
    <category domain="category" nicename="politique"><![CDATA[Politique]]></category>
    <category domain="post_tag" nicename="maroua"><![CDATA[Maroua]]></category>
    <category domain="post_tag" nicename="elections"><![CDATA[Élections]]></category>
    <wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>90</wp:meta_value></wp:postmeta>
  </item>
  <item>
    <title>Brouillon jamais publié</title>
    <wp:post_id>13</wp:post_id>
    <wp:status>draft</wp:status>
    <wp:post_type>post</wp:post_type>
  </item>
  <item>
    <title>À propos</title>
    <wp:post_id>15</wp:post_id>
    <wp:status>publish</wp:status>
    <wp:post_type>page</wp:post_type>
  </item>
  <item>
    <title>Le Logone en crue</title>
    <link>https://ancien.example.cm/2018/08/logone/</link>
    <dc:creator><![CDATA[moussa]]></dc:creator>
    <content:encoded><![CDATA[Le fleuve est sorti de son lit.]]></content:encoded>
    <wp:post_id>14</wp:post_id>
    <wp:post_date_gmt>2018-08-20 12:00:00</wp:post_date_gmt>
    <wp:status>publish</wp:status>
    <wp:post_type>post</wp:post_type>
  </item>
  <item>
    <title>urne</title>
    <excerpt:encoded><![CDATA[Bureau de vote]]></excerpt:encoded>
    <wp:post_id>90</wp:post_id>
    <wp:post_type>attachment</wp:post_type>
    <wp:attachment_url>https://ancien.example.cm/wp-content/uploads/urne.jpg</wp:attachment_url>
  </item>
</channel>
</rss>
XML;
    }
}
