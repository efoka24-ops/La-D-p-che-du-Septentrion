<?php

declare(strict_types=1);

namespace App\Common\Auth;

/** Numéros de téléphone au format international ; un numéro à 9 chiffres est camerounais (+237). */
final class Phone
{
    public static function normalise(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }
        $digits = preg_replace('/[^\d+]/', '', $input) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = '+' . substr($digits, 2);
        }
        if (preg_match('/^[26]\d{8}$/', $digits)) {
            $digits = '+237' . $digits;
        } elseif (preg_match('/^237\d{9}$/', $digits)) {
            $digits = '+' . $digits;
        }

        return preg_match('/^\+\d{8,15}$/', $digits) ? $digits : null;
    }
}
