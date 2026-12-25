<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Lecteur d'une source de reprise. Le lecteur définitif dépend de l'inventaire (T004) ;
 * deux sont fournis : le format d'échange JSON Lines (docs/reprise-format.md) et l'export WordPress.
 */
interface SourceReader
{
    /**
     * Éléments de la source, dans un ordre stable (la position sert à reprendre après un arrêt).
     * Un élément illisible est rendu sous la forme d'un message d'erreur (chaîne).
     *
     * @return \Generator<int, SourceItem|string>
     */
    public function items(string $path): \Generator;
}
