<?php

declare(strict_types=1);

namespace Tests\Http;

use Tests\Support\AppTestCase;

final class StaticPagesTest extends AppTestCase
{
    /** @return list<array{string, string, string}> */
    public static function pages(): array
    {
        return [
            ['/a-propos', '/en/about', 'À propos'],
            ['/mentions-legales', '/en/legal-notice', 'Mentions légales'],
            ['/confidentialite', '/en/privacy', 'Données personnelles'],
            ['/conditions', '/en/terms', 'Conditions'],
            ['/contact', '/en/contact', 'Contact'],
        ];
    }

    /** @dataProvider pages */
    public function testFixedPagesExistInBothLanguagesAndPointToEachOther(string $fr, string $en, string $title): void
    {
        $page = $this->request('GET', $fr);
        self::assertSame(200, $page->getStatusCode());
        $html = $this->body($page);
        self::assertStringContainsString($title, $html);
        self::assertStringContainsString('href="' . $en . '" hreflang="en"', $html, 'sélecteur de langue vers la page équivalente');

        $english = $this->request('GET', $en);
        self::assertSame(200, $english->getStatusCode());
        self::assertStringContainsString('<html lang="en">', $this->body($english));
        self::assertStringContainsString('href="' . $fr . '" hreflang="fr"', $this->body($english));
    }

    public function testLegalNoticeNamesThePublisherAndTheDirector(): void
    {
        $html = $this->body($this->request('GET', '/mentions-legales'));
        self::assertStringContainsString('TRU GROUP SARL', $html);
        self::assertStringContainsString('désigné à l’installation', $html, 'avant l’installation');

        $id = $this->makeUser(['directeur_publication'], 'dp@exemple.test');
        $this->pdo->exec("UPDATE users SET name = 'Directrice Exemple' WHERE id = $id");
        self::assertStringContainsString('Directrice Exemple', $this->body($this->request('GET', '/mentions-legales')));
    }

    public function testFooterLinksToFixedPages(): void
    {
        $fr = $this->body($this->request('GET', '/'));
        foreach (['/a-propos', '/mentions-legales', '/confidentialite', '/conditions', '/contact'] as $path) {
            self::assertStringContainsString('href="' . $path . '"', $fr);
        }
        self::assertStringContainsString('href="/en/legal-notice"', $this->body($this->request('GET', '/en/')));
    }
}
