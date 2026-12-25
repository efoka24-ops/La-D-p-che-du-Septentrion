<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Media\MediaLibrary;
use App\Newsroom\Workflow;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Tests\Support\AppTestCase;

/** T035 (US5) : tailles WebP, métadonnées retirées, 10 Mo au plus, crédit et texte alternatif exigés, suppression refusée si utilisé. */
final class MediaTest extends AppTestCase
{
    private string $dir;
    private int $section;
    private int $journaliste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/dds-media-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/originaux', 0777, true);
        mkdir($this->dir . '/public', 0777, true);
        $this->configure(['MEDIA_STORAGE_DIR' => $this->dir . '/originaux', 'MEDIA_PUBLIC_DIR' => $this->dir . '/public']);
        $this->section = $this->makeSection('Société', 'Society');
        $this->journaliste = $this->makeUser(['journaliste'], sections: [$this->section]);
        $this->loginAs($this->journaliste);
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

    // Scénario 1 : tailles adaptées aux écrans

    public function testImportCreatesLightWebpSizes(): void
    {
        $id = $this->import($this->jpeg(1600, 1067));
        $media = $this->library()->find($id);

        self::assertSame('image', $media['kind']);
        self::assertSame([160, 400, 800, 1200], array_column($media['variants'], 'width'));
        foreach ($media['variants'] as $v) {
            $bytes = (string) file_get_contents($this->dir . '/public/' . $v['path']);
            self::assertSame('WEBP', substr($bytes, 8, 4), 'format WebP');
            self::assertLessThan($media['bytes'], strlen($bytes));
        }
        self::assertSame(534, $media['variants'][2]['height'], 'proportions gardées (533,5 arrondi)');
        self::assertFileExists($this->dir . '/originaux/' . $media['original_path'], 'original hors de la racine web');
    }

    public function testSmallImagesAreNeverEnlarged(): void
    {
        $media = $this->library()->find($this->import($this->jpeg(500, 300)));
        self::assertSame([160, 400, 500], array_column($media['variants'], 'width'));
    }

    // Scénario 4 : position retirée d'une photo de téléphone

    public function testLocationMetadataIsRemovedAndOrientationApplied(): void
    {
        $id = $this->import($this->jpeg(300, 200, exif: true));
        $media = $this->library()->find($id);

        self::assertSame([200, 300], [$media['width'], $media['height']], 'photo prise en portrait, remise droite');
        $files = [$this->dir . '/originaux/' . $media['original_path'], ...array_map(fn ($v) => $this->dir . '/public/' . $v['path'], $media['variants'])];
        foreach ($files as $file) {
            $bytes = (string) file_get_contents($file);
            self::assertStringNotContainsString('Exif', $bytes, basename($file));
            self::assertStringNotContainsString('Maroua', $bytes, basename($file));
            self::assertStringNotContainsString('10.5910', $bytes, basename($file));
        }
    }

    // Formats et poids

    public function testOnlyJpegPngAndWebpUpTo10MbAreAccepted(): void
    {
        $gif = $this->tmp('anim.gif');
        imagegif(imagecreatetruecolor(10, 10), $gif);
        self::assertStringContainsString('JPG, PNG ou WebP', $this->flashAfter($this->upload($gif, 'anim.gif', 'image/gif')));

        $fake = $this->tmp('faux.jpg');
        file_put_contents($fake, '<?php echo "pas une image";');
        self::assertStringContainsString('JPG, PNG ou WebP', $this->flashAfter($this->upload($fake, 'faux.jpg', 'image/jpeg')));

        $video = $this->tmp('clip.mp4');
        file_put_contents($video, str_repeat("\0", 64));
        self::assertStringContainsString('lien', $this->flashAfter($this->upload($video, 'clip.mp4', 'video/mp4')));

        $big = $this->tmp('lourde.jpg');
        copy($this->jpeg(40, 40), $big);
        $fh = fopen($big, 'ab');
        fwrite($fh, str_repeat('x', 10 * 1024 * 1024));
        fclose($fh);
        self::assertStringContainsString('10 Mo', $this->flashAfter($this->upload($big, 'lourde.jpg', 'image/jpeg')));

        $png = $this->tmp('carte.png');
        imagepng(imagecreatetruecolor(450, 300), $png);
        $this->upload($png, 'carte.png', 'image/png');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM media WHERE kind = 'image'")->fetchColumn());
    }

    public function testSameImageImportedTwiceIsNotDuplicated(): void
    {
        $file = $this->jpeg(600, 400);
        $first = $this->import($file);
        $this->upload($file, 'photo.jpg', 'image/jpeg');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM media')->fetchColumn());
        self::assertSame($first, (int) $this->pdo->query('SELECT id FROM media')->fetchColumn());
    }

    // Scénario 5 : vidéo et son par lien seulement

    public function testVideoAndSoundAreAddedByLinkOnly(): void
    {
        $this->submit('/redaction/medias/liens', ['url' => 'https://vimeo.com/1234', 'credit' => 'X']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM media')->fetchColumn());

        $this->submit('/redaction/medias/liens', ['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'caption_fr' => 'Reportage', 'credit' => 'DS TV']);
        $this->submit('/redaction/medias/liens', ['url' => 'https://soundcloud.com/radio-maroua/journal', 'caption_fr' => 'Journal', 'credit' => 'Radio']);
        self::assertSame(['audio', 'video'], $this->pdo->query('SELECT kind FROM media ORDER BY kind')->fetchAll(\PDO::FETCH_COLUMN));
    }

    // Scénario 2 : validation bloquée sans crédit, légende ou texte alternatif

    public function testValidationIsBlockedUntilTheImageIsDocumented(): void
    {
        $media = $this->import($this->jpeg(800, 600), ['credit' => '', 'alt_fr' => '', 'alt_en' => '', 'caption_fr' => '', 'caption_en' => '']);
        $id = $this->articleInReview(['blocks' => [['id' => 'i', 'type' => 'image', 'data' => ['media_id' => $media]], ['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Texte']]]]);
        $sr = $this->current($this->makeUser(['secretaire_redaction']));

        try {
            $this->service(Workflow::class)->validate($sr, $id);
            self::fail('validation acceptée');
        } catch (ArticleRefused $e) {
            foreach (['crédit', 'texte alternatif', 'légende', 'anglais'] as $word) {
                self::assertStringContainsString($word, $e->getMessage());
            }
        }

        $this->library()->update($this->current($this->journaliste), $media, ['credit' => 'Abdou Ibrahim / DS', 'alt_fr' => 'Marché de Maroua', 'alt_en' => 'Maroua market', 'caption_fr' => 'Le marché', 'caption_en' => 'The market', 'rights' => 'propriete']);
        $this->service(Workflow::class)->validate($sr, $id);
        self::assertSame('valide', $this->service(Articles::class)->find($id)['status']);
    }

    public function testHeroImageIsCheckedToo(): void
    {
        $media = $this->import($this->jpeg(800, 600), ['credit' => '']);
        $id = $this->articleInReview(['hero_media_id' => (string) $media]);
        $problems = $this->service(Workflow::class)->problems($this->service(Articles::class)->find($id));

        self::assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, 'crédit')));
    }

    // Scénario 3 : droits limités signalés

    public function testExpiredOrUsedUpRightsAreFlaggedAndBlockValidation(): void
    {
        $agency = $this->import($this->jpeg(800, 600), ['rights' => 'agence', 'rights_until' => '2027-01-10']);
        $list = $this->body($this->get('/redaction/medias?alerte=droits'));
        self::assertStringContainsString('Droits expirés', $list);

        $id = $this->articleInReview(['hero_media_id' => (string) $agency]);
        $problems = $this->service(Workflow::class)->problems($this->service(Articles::class)->find($id));
        self::assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, 'droits')));

        $single = $this->import($this->jpeg(810, 600), ['rights' => 'usage_unique']);
        $first = $this->articleInReview(['hero_media_id' => (string) $single]);
        $rc = $this->current($this->makeUser(['redacteur_en_chef']));
        $this->service(Workflow::class)->validateAndPublish($rc, $first);
        $second = $this->articleInReview(['hero_media_id' => (string) $single]);
        $problems = $this->service(Workflow::class)->problems($this->service(Articles::class)->find($second));
        self::assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, 'usage unique')));
        self::assertStringContainsString('Usage unique atteint', $this->body($this->get('/redaction/medias?alerte=droits')));
    }

    // Scénario 6 : média utilisé non supprimable

    public function testUsedMediaCannotBeDeleted(): void
    {
        $used = $this->import($this->jpeg(800, 600));
        $this->articleInReview(['blocks' => [['id' => 'i', 'type' => 'image', 'data' => ['media_id' => $used]]]]);
        $this->submit("/redaction/medias/$used/supprimer");
        self::assertNotNull($this->library()->find($used));
        self::assertStringContainsString('utilisé', $this->body($this->get("/redaction/medias/$used")));

        $free = $this->import($this->jpeg(820, 600));
        $files = array_map(fn ($v) => $this->dir . '/public/' . $v['path'], $this->library()->find($free)['variants']);
        $this->submit("/redaction/medias/$free/supprimer");
        self::assertNull($this->library()->find($free));
        foreach ($files as $file) {
            self::assertFileDoesNotExist($file);
        }
    }

    // Rendu, recadrage, sélecteur

    public function testArticleRendersResponsiveImagesWithCredit(): void
    {
        $media = $this->import($this->jpeg(1600, 1000));
        $id = $this->articleInReview(['blocks' => [['id' => 'i', 'type' => 'image', 'data' => ['media_id' => $media]]]]);
        $html = $this->body($this->get("/redaction/articles/$id/apercu/en"));

        self::assertMatchesRegularExpression('#srcset="/media/[^"]+-400\.webp 400w, /media/[^"]+-800\.webp 800w#', $html);
        self::assertStringContainsString('alt="Maroua market"', $html);
        self::assertStringContainsString('Photo: Abdou Ibrahim / DS', $html);
        self::assertStringContainsString('loading="lazy"', $html);
    }

    public function testCropRegeneratesTheSizes(): void
    {
        $id = $this->import($this->jpeg(1600, 900));
        $before = $this->library()->find($id)['variants'][0]['path'];
        $this->submit("/redaction/medias/$id/recadrer", ['ratio' => '1:1', 'fx' => '0.5', 'fy' => '0.5']);
        $media = $this->library()->find($id);

        self::assertSame($media['variants'][2]['width'], $media['variants'][2]['height'], 'carré');
        self::assertNotSame($before, $media['variants'][0]['path'], 'nouvelle adresse après recadrage');
        self::assertFileDoesNotExist($this->dir . '/public/' . $before);
    }

    public function testPickerListsImagesForWritersOnly(): void
    {
        $this->import($this->jpeg(800, 600));
        $json = json_decode($this->body($this->get('/redaction/medias/choisir?q=market')), true);
        self::assertCount(1, $json);
        self::assertStringEndsWith('-160.webp', $json[0]['thumb']);

        $this->loginAs($this->makeUser(['contributeur'], sections: [$this->section]));
        self::assertSame(200, $this->get('/redaction/medias/choisir')->getStatusCode(), 'un contributeur choisit une image existante');
        self::assertSame(403, $this->upload($this->jpeg(100, 100), 'x.jpg', 'image/jpeg')->getStatusCode(), 'mais n’importe pas');
        $this->loginAs($this->makeUser(['commercial']));
        self::assertSame(403, $this->get('/redaction/medias')->getStatusCode());
    }

    // Outils

    private function library(): MediaLibrary
    {
        return $this->service(MediaLibrary::class);
    }

    private function current(int $id): \App\Common\Auth\CurrentUser
    {
        return $this->service(Users::class)->current($id);
    }

    /** @param array<string, string> $meta */
    private function import(string $file, array $meta = []): int
    {
        $meta += ['credit' => 'Abdou Ibrahim / DS', 'caption_fr' => 'Le marché', 'caption_en' => 'The market', 'alt_fr' => 'Marché de Maroua', 'alt_en' => 'Maroua market', 'rights' => 'propriete'];
        $response = $this->upload($file, 'photo.jpg', 'image/jpeg', $meta);
        self::assertSame(303, $response->getStatusCode(), $this->body($response));

        return (int) $this->pdo->query('SELECT MAX(id) FROM media')->fetchColumn();
    }

    /** @param array<string, string> $fields */
    private function upload(string $file, string $name, string $type, array $fields = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://www.exemple.test/redaction/medias', ['REMOTE_ADDR' => '197.159.0.10'])
            ->withParsedBody($fields + ['_csrf' => $this->session->csrfToken()])
            ->withUploadedFiles(['fichier' => new UploadedFile($file, $name, $type, filesize($file), UPLOAD_ERR_OK)]);

        return $this->app()->handle($request);
    }

    private function flashAfter(ResponseInterface $response): string
    {
        return $this->body($this->get('/redaction/medias'));
    }

    /** @param array<string, mixed> $fields */
    private function articleInReview(array $fields): int
    {
        $articles = $this->service(Articles::class);
        $author = $this->current($this->journaliste);
        $id = $articles->create($author, $this->section);
        $blocks = $fields['blocks'] ?? [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Texte']]];
        foreach (['fr', 'en'] as $lang) {
            $articles->save($author, $id, $lang, ['title' => "Titre $lang $id", 'lede' => 'Chapeau', 'blocks' => ['blocks' => $blocks]] + (isset($fields['hero_media_id']) ? ['hero_media_id' => $fields['hero_media_id']] : []), false);
        }
        $articles->release($author, $id);
        $sr = $this->current($this->makeUser(['secretaire_redaction']));
        $workflow = $this->service(Workflow::class);
        $workflow->propose($author, $id);
        $workflow->startReview($sr, $id);
        $workflow->markReviewed($sr, $id, 'fr');
        $workflow->markReviewed($sr, $id, 'en');

        return $id;
    }

    private function tmp(string $name): string
    {
        return $this->dir . '/' . $name;
    }

    /** JPEG de test, avec en option un bloc EXIF (orientation portrait, position GPS en clair). */
    private function jpeg(int $w, int $h, bool $exif = false): string
    {
        static $n = 0;
        $img = imagecreatetruecolor($w, $h);
        imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, 180 + ($n % 50), 35, 24));
        for ($i = 0; $i < 40; $i++) {
            imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), imagecolorallocate($img, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        imagejpeg($img, null, 90);
        $bytes = (string) ob_get_clean();
        if ($exif) {
            $desc = "GPS 10.5910N 14.3159E Maroua\0";
            $ifd = pack('v', 2)
                . pack('vvVvv', 0x0112, 3, 1, 6, 0)            // Orientation = 6 (90° horaire)
                . pack('vvVV', 0x010E, 2, strlen($desc), 38)    // ImageDescription
                . pack('V', 0);
            $tiff = 'II' . pack('v', 42) . pack('V', 8) . $ifd . $desc;
            $app1 = "Exif\0\0" . $tiff;
            $bytes = "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($bytes, 2);
        }
        $file = $this->tmp('photo-' . ++$n . '.jpg');
        file_put_contents($file, $bytes);

        return $file;
    }
}
