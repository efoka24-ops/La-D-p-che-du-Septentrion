<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

/** Montants affichés en francs CFA : « 3 000 FCFA ». */
final class Money
{
    public static function fcfa(int $amount): string
    {
        return number_format($amount, 0, ',', ' ') . ' FCFA';
    }

    /** Numéro au format MSISDN attendu par la passerelle : +237690000101 → 237690000101. */
    public static function msisdn(string $phone): string
    {
        return ltrim($phone, '+');
    }
}
