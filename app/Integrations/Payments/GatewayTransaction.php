<?php

declare(strict_types=1);

namespace App\Integrations\Payments;

/** Transaction telle que la passerelle la décrit. Seul COMPLETED prouve un paiement ; FAILED prouve un échec. */
final class GatewayTransaction
{
    public function __construct(
        public readonly string $id,
        public readonly string $status, // PENDING, PROCESSING, COMPLETED, FAILED, NEEDS_ATTENTION
        public readonly string $reference,
        public readonly int $amount,
        public readonly string $provider,
    ) {
    }

    public function completed(): bool
    {
        return $this->status === 'COMPLETED';
    }

    /** Échec prouvé. NEEDS_ATTENTION n'est jamais un échec : il reste en attente de vérification. */
    public function failed(): bool
    {
        return $this->status === 'FAILED';
    }
}
