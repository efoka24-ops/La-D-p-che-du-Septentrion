<?php

declare(strict_types=1);

namespace App\Newsroom\Articles;

/**
 * Action refusée sur un article, avec un message pour la rédaction.
 * Code : 403 (droits), 409 (verrou ou état), 422 (contenu incomplet).
 */
final class ArticleRefused extends \DomainException
{
    public static function forbidden(string $message = 'Vous n’avez pas accès à cet article.'): self
    {
        return new self($message, 403);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 409);
    }

    public static function invalid(string $message): self
    {
        return new self($message, 422);
    }
}
