<?php

declare(strict_types=1);

namespace App\Import;

/** Téléchargement d'une image de l'ancien site vers un fichier temporaire (remplacé dans les tests). */
interface ImageFetcher
{
    /** Chemin du fichier temporaire, ou null si l'image n'a pas pu être récupérée. */
    public function fetch(string $url): ?string;
}
