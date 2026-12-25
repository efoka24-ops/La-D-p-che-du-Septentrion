<?php

declare(strict_types=1);

namespace App\Common;

use DateTimeImmutable;
use DateTimeZone;

/** Dates stockées en UTC, affichées en heure du Cameroun (data-model, règle 4). */
final class Time
{
    public const ZONE = 'Africa/Douala';

    public static function local(?string $utc, string $format = 'd/m/Y H:i'): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }

        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::ZONE))->format($format);
    }

    /** Heure du Cameroun saisie dans un formulaire (« 2027-01-15T18:30 ») vers UTC. */
    public static function toUtc(string $local): ?string
    {
        try {
            $date = new DateTimeImmutable($local, new DateTimeZone(self::ZONE));
        } catch (\Exception) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
