<?php

declare(strict_types=1);

namespace App\Common;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Horloge de l'application. Toutes les dates sont stockées en UTC (data-model, règle 4)
 * et affichées en heure du Cameroun. Les tests utilisent une horloge figée.
 */
class Clock
{
    public const DISPLAY_TIMEZONE = 'Africa/Douala';

    private ?DateTimeImmutable $frozen = null;

    public function now(): DateTimeImmutable
    {
        return $this->frozen ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** Fige l'heure (tests). */
    public function freeze(DateTimeImmutable|string $at): void
    {
        $this->frozen = is_string($at) ? new DateTimeImmutable($at, new DateTimeZone('UTC')) : $at;
    }

    public function advance(string $modifier): void
    {
        $this->frozen = $this->now()->modify($modifier);
    }

    /** Date au format stocké en base (UTC). */
    public function stamp(?DateTimeImmutable $at = null): string
    {
        return ($at ?? $this->now())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function parse(string $stored): DateTimeImmutable
    {
        return new DateTimeImmutable($stored, new DateTimeZone('UTC'));
    }
}
