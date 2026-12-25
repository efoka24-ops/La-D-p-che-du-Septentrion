<?php

declare(strict_types=1);

namespace App\Readers\Newsletters;

/** Saisie refusée (422) ou action interdite (403), avec un message pour l'utilisateur. */
final class NewsletterRefused extends \DomainException
{
    public function __construct(string $message, int $code = 422)
    {
        parent::__construct($message, $code);
    }
}
