<?php

declare(strict_types=1);

namespace App\Newsroom\Live;

/** Action refusée sur un direct. Code : 403 (droits), 404 (introuvable), 409 (direct clos), 422 (saisie). */
final class LiveRefused extends \DomainException
{
    public static function forbidden(string $message): self
    {
        return new self($message, 403);
    }

    public static function notFound(): self
    {
        return new self('Direct introuvable.', 404);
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
