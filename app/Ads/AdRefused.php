<?php

declare(strict_types=1);

namespace App\Ads;

/** Action refusée sur une campagne : 403 (droits) ou 422 (saisie, visuel). */
final class AdRefused extends \DomainException
{
    public static function forbidden(string $message = 'Seul le commercial gère les campagnes.'): self
    {
        return new self($message, 403);
    }

    public static function invalid(string $message): self
    {
        return new self($message, 422);
    }
}
