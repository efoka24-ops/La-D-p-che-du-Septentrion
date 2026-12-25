<?php

declare(strict_types=1);

namespace App\Newsroom\Blocks;

/** Ce dont le rendu a besoin hors des blocs : médias, articles liés, langue de la page. */
interface BlockContext
{
    /**
     * @return array{src: string, srcset: string, width: int, height: int, alt: string, caption: string, credit: string}|null
     */
    public function media(int $id): ?array;

    /** @return array{title: string, url: string, kicker: string}|null article publié dans la langue de la page */
    public function related(int $articleId): ?array;

    public function lang(): string;
}
