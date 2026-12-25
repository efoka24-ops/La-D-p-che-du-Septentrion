<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

/** Droits ouverts à un lecteur par son abonnement (titulaire ou compte rattaché). */
final class Access
{
    public function __construct(
        public readonly int $subscriptionId,
        public readonly string $plan,
        public readonly string $status,
        public readonly bool $trial,
        public readonly bool $pdf,
        public readonly bool $archives,
        public readonly bool $adFree,
        public readonly string $endsAt,
        public readonly bool $holder,
    ) {
    }
}
