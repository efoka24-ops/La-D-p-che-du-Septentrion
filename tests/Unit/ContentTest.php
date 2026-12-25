<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Newsroom\Blocks\BlockCleaner;
use App\Newsroom\Blocks\BlockContext;
use App\Newsroom\Blocks\BlockRenderer;
use App\Newsroom\Blocks\EmbedUrl;
use App\Newsroom\Blocks\HtmlCleaner;
use App\Newsroom\Blocks\MapUrl;
use PHPUnit\Framework\TestCase;

/** T023 (US2) : nettoyage du contenu collé, rendu des blocs, liens acceptés, notes jamais publiques. */
final class ContentTest extends TestCase
{
    private BlockCleaner $cleaner;
    private BlockRenderer $renderer;

    protected function setUp(): void
    {
        $this->cleaner = new BlockCleaner(new HtmlCleaner());
        $this->renderer = new BlockRenderer();
    }

    // Scénario 2 : texte collé depuis Word ou un site

    public function testTextPastedFromWordKeepsOnlyAllowedMarkup(): void
    {
        $word = '<p class="MsoNormal" style="margin:0cm;font-family:Calibri"><span style="mso-bidi-font-weight:bold">'
            . '<b>Maroua</b>, le <i>14 janvier</i></span><o:p></o:p></p><!--[if gte mso 9]><xml><w:WordDocument></w:WordDocument></xml><![endif]-->'
            . '<script>alert(1)</script><a href="https://www.exemple.cm/page" onclick="vol()" style="color:red">source</a>';

        $clean = (new HtmlCleaner())->inline($word);

        self::assertStringContainsString('<b>Maroua</b>', $clean);
        self::assertStringContainsString('<i>14 janvier</i>', $clean);
        self::assertStringContainsString('href="https://www.exemple.cm/page"', $clean);
        foreach (['<script', 'alert(1)', 'style=', 'class=', 'onclick', 'mso', '<o:p', 'WordDocument', '<span', '<p'] as $bad) {
            self::assertStringNotContainsString($bad, $clean, $bad);
        }
    }

    public function testDangerousLinksAndAttributesAreRemoved(): void
    {
        $clean = (new HtmlCleaner())->inline('<a href="javascript:alert(1)">x</a> <img src=x onerror="alert(1)"> <iframe src="https://mal.example"></iframe> <a href="https://ok.cm" target="_blank">ok</a>');

        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringNotContainsString('<img', $clean);
        self::assertStringNotContainsString('<iframe', $clean);
        self::assertStringContainsString('<a href="https://ok.cm"', $clean);
        self::assertStringContainsString('rel="noopener noreferrer nofollow"', $clean, 'liens externes sans transmission de référent');
    }

    public function testPlainTextStripsEverything(): void
    {
        self::assertSame('Titre & suite', (new HtmlCleaner())->text("<b>Titre</b> &amp; <script>x()</script>suite\n"));
    }

    public function testCleanerKeepsKnownBlocksAndDropsTheRest(): void
    {
        $cleaned = $this->cleaner->clean(['blocks' => [
            ['id' => 'a1', 'type' => 'paragraph', 'data' => ['text' => 'Bonjour <span style="x">Garoua</span><script>x</script>']],
            ['id' => 'a2', 'type' => 'header', 'data' => ['text' => 'Intertitre', 'level' => 1]],
            ['id' => 'a3', 'type' => 'raw', 'data' => ['html' => '<div onclick="x">brut</div>']],
            ['id' => '<script>', 'type' => 'quote', 'data' => ['text' => 'Citation', 'caption' => 'Un élu']],
            ['id' => 'a5', 'type' => 'list', 'data' => ['style' => 'ordered', 'items' => [['content' => 'un', 'items' => []], ['content' => '<b>deux</b>', 'items' => []]]]],
            ['id' => 'a6', 'type' => 'box', 'data' => ['title' => 'Repères', 'text' => '<u>Chiffres</u> clés']],
            ['id' => 'a7', 'type' => 'paragraph', 'data' => ['text' => '   ']],
        ]]);

        $types = array_column($cleaned->blocks, 'type');
        self::assertSame(['paragraph', 'header', 'quote', 'list', 'box'], $types);
        self::assertSame('Bonjour Garoua', $cleaned->blocks[0]['data']['text']);
        self::assertSame(2, $cleaned->blocks[1]['data']['level'], 'pas de h1 dans le corps');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{1,40}$/', $cleaned->blocks[2]['id'], 'identifiant de bloc assaini');
        self::assertSame(['un', '<b>deux</b>'], array_column($cleaned->blocks[3]['data']['items'], 'content'));
        self::assertContains('Bloc « raw » non pris en charge : retiré.', $cleaned->rejected);
    }

    // Vidéo, son et carte : seulement par lien, depuis les services acceptés (FR-005)

    public function testEmbedsAreAcceptedOnlyFromYoutubeFacebookAndSoundcloud(): void
    {
        $ok = [
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ' => ['youtube', 'dQw4w9WgXcQ'],
            'https://youtu.be/dQw4w9WgXcQ?t=10' => ['youtube', 'dQw4w9WgXcQ'],
            'https://www.youtube.com/shorts/dQw4w9WgXcQ' => ['youtube', 'dQw4w9WgXcQ'],
            'https://www.facebook.com/LaDepeche/videos/1234567890/' => ['facebook', null],
            'https://fb.watch/abcDEF12/' => ['facebook', null],
            'https://soundcloud.com/radio-maroua/journal-du-matin' => ['soundcloud', null],
        ];
        foreach ($ok as $url => [$service, $id]) {
            $embed = EmbedUrl::parse($url);
            self::assertNotNull($embed, $url);
            self::assertSame($service, $embed->service, $url);
            if ($id !== null) {
                self::assertSame($id, $embed->id);
            }
        }
        foreach ([
            'https://vimeo.com/123456',
            'https://www.youtube.com.evil.example/watch?v=dQw4w9WgXcQ',
            'http://www.youtube.com/watch?v=dQw4w9WgXcQ"><script>',
            'javascript:alert(1)',
            'https://example.com/video.mp4',
            'https://www.dailymotion.com/video/x7',
        ] as $bad) {
            self::assertNull(EmbedUrl::parse($bad), $bad);
        }
    }

    public function testMapsAreAcceptedOnlyFromOpenStreetMap(): void
    {
        $map = MapUrl::parse('https://www.openstreetmap.org/#map=13/10.5910/14.3159');
        self::assertNotNull($map);
        self::assertEqualsWithDelta(10.5910, $map->lat, 0.0001);
        self::assertEqualsWithDelta(14.3159, $map->lon, 0.0001);
        self::assertSame(13, $map->zoom);

        $marker = MapUrl::parse('https://www.openstreetmap.org/?mlat=9.3017&mlon=13.3921#map=15/9.3017/13.3921');
        self::assertNotNull($marker);
        self::assertTrue($marker->marker);

        foreach (['https://maps.google.com/?q=10,14', 'https://www.openstreetmap.org.evil.example/#map=13/10/14', 'https://www.openstreetmap.org/#map=99/500/14'] as $bad) {
            self::assertNull(MapUrl::parse($bad), $bad);
        }
    }

    public function testCleanerRejectsEmbedsAndMapsFromOtherSites(): void
    {
        $cleaned = $this->cleaner->clean(['blocks' => [
            ['id' => 'e1', 'type' => 'embed', 'data' => ['url' => 'https://vimeo.com/123456']],
            ['id' => 'e2', 'type' => 'embed', 'data' => ['url' => 'https://youtu.be/dQw4w9WgXcQ', 'caption' => 'Le <b>reportage</b>']],
            ['id' => 'm1', 'type' => 'map', 'data' => ['url' => 'https://maps.google.com/?q=1,2']],
            ['id' => 'm2', 'type' => 'map', 'data' => ['url' => 'https://www.openstreetmap.org/#map=13/10.5910/14.3159', 'caption' => 'Maroua']],
        ]]);

        self::assertSame(['e2', 'm2'], array_column($cleaned->blocks, 'id'));
        self::assertSame('youtube', $cleaned->blocks[0]['data']['service']);
        self::assertCount(2, $cleaned->rejected);
        self::assertStringContainsString('YouTube, Facebook ou SoundCloud', $cleaned->rejected[0]);
        self::assertStringContainsString('OpenStreetMap', $cleaned->rejected[1]);
    }

    // Rendu serveur des blocs

    public function testBlocksRenderToSemanticHtml(): void
    {
        $blocks = $this->cleaner->clean(['blocks' => [
            ['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => 'Le <b>marché</b> de Maroua']],
            ['id' => 'h1', 'type' => 'header', 'data' => ['text' => 'La saison sèche', 'level' => 2]],
            ['id' => 'q1', 'type' => 'quote', 'data' => ['text' => 'Nous attendons la pluie.', 'caption' => 'Un cultivateur']],
            ['id' => 'l1', 'type' => 'list', 'data' => ['style' => 'unordered', 'items' => [['content' => 'Mil', 'items' => []], ['content' => 'Sorgho', 'items' => []]]]],
            ['id' => 'b1', 'type' => 'box', 'data' => ['title' => 'Repères', 'text' => '3 régions']],
        ]])->blocks;

        $html = $this->renderer->render($blocks, $this->context());

        self::assertStringContainsString('<p>Le <b>marché</b> de Maroua</p>', $html);
        self::assertStringContainsString('<h2 id="p-h1">La saison sèche</h2>', $html);
        self::assertStringContainsString('<blockquote class="quote"><p>Nous attendons la pluie.</p><footer>Un cultivateur</footer></blockquote>', $html);
        self::assertStringContainsString('<ul><li>Mil</li><li>Sorgho</li></ul>', $html);
        self::assertStringContainsString('<aside class="box"><h3>Repères</h3><p>3 régions</p></aside>', $html);
    }

    public function testVideoAndMapLoadOnlyOnDemandForSlowNetworks(): void
    {
        $blocks = $this->cleaner->clean(['blocks' => [
            ['id' => 'v1', 'type' => 'embed', 'data' => ['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'caption' => 'Reportage']],
            ['id' => 'm1', 'type' => 'map', 'data' => ['url' => 'https://www.openstreetmap.org/#map=13/10.5910/14.3159']],
        ]])->blocks;

        $html = $this->renderer->render($blocks, $this->context());

        self::assertStringNotContainsString('<iframe', $html, 'aucun lecteur chargé avant le clic (3G)');
        self::assertStringContainsString('data-embed="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"', $html);
        self::assertStringContainsString('href="https://www.youtube.com/watch?v=dQw4w9WgXcQ"', $html, 'lien direct si le script ne tourne pas');
        self::assertStringContainsString('data-embed="https://www.openstreetmap.org/export/embed.html?bbox=', $html);
        self::assertStringContainsString('<figcaption>Reportage</figcaption>', $html);
    }

    public function testImageAndRelatedBlocksUseTheContext(): void
    {
        $blocks = $this->cleaner->clean(['blocks' => [
            ['id' => 'i1', 'type' => 'image', 'data' => ['media_id' => 7]],
            ['id' => 'i2', 'type' => 'image', 'data' => ['media_id' => 999]],
            ['id' => 'r1', 'type' => 'related', 'data' => ['article_id' => 3]],
        ]])->blocks;

        $html = $this->renderer->render($blocks, $this->context());

        self::assertStringContainsString('alt="Le marché de Maroua"', $html);
        self::assertStringContainsString('Photo : Archives DS', $html);
        self::assertStringContainsString('loading="lazy"', $html);
        self::assertStringNotContainsString('999', $html, 'média absent : bloc ignoré');
        self::assertStringContainsString('<a href="/politique/elections">Élections : le calendrier</a>', $html);
    }

    public function testRenderedTextIsEscaped(): void
    {
        $html = $this->renderer->render([
            ['id' => 'x', 'type' => 'quote', 'data' => ['text' => 'ok', 'caption' => '<script>x</script>']],
        ], $this->context());

        self::assertStringNotContainsString('<script>', $html);
    }

    public function testPlainTextForSearchAndReadingTime(): void
    {
        $blocks = $this->cleaner->clean(['blocks' => [
            ['id' => 'p1', 'type' => 'paragraph', 'data' => ['text' => 'Le <b>marché</b>']],
            ['id' => 'b1', 'type' => 'box', 'data' => ['title' => 'Repères', 'text' => 'trois']],
        ]])->blocks;

        self::assertSame("Le marché\nRepères\ntrois", $this->renderer->plainText($blocks));
    }

    // Notes internes : jamais publiques (constitution III, plan point 7)

    public function testNoPublicTemplateOrControllerReadsInternalNotes(): void
    {
        $files = [
            ...glob(dirname(__DIR__, 2) . '/templates/public/*.twig'),
            ...glob(dirname(__DIR__, 2) . '/templates/layouts/public.twig'),
            ...glob(dirname(__DIR__, 2) . '/app/Public/*.php'),
            ...glob(dirname(__DIR__, 2) . '/app/Newsroom/Blocks/*.php'),
        ];
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/article_notes|\bnotes\b|ArticleNotes/i', $source, basename($file));
        }
    }

    private function context(): BlockContext
    {
        return new class implements BlockContext {
            public function media(int $id): ?array
            {
                return $id === 7 ? [
                    'src' => '/media/7-800.webp', 'srcset' => '/media/7-400.webp 400w, /media/7-800.webp 800w',
                    'width' => 800, 'height' => 533, 'alt' => 'Le marché de Maroua', 'caption' => 'Le marché', 'credit' => 'Archives DS',
                ] : null;
            }

            public function related(int $articleId): ?array
            {
                return $articleId === 3 ? ['title' => 'Élections : le calendrier', 'url' => '/politique/elections', 'kicker' => 'Politique'] : null;
            }

            public function lang(): string
            {
                return 'fr';
            }
        };
    }
}
