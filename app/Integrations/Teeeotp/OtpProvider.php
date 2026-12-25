<?php

declare(strict_types=1);

namespace App\Integrations\Teeeotp;

/**
 * Codes SMS à usage unique. teeeotp génère et vérifie le code : l'application ne garde
 * que l'identifiant de la demande.
 */
interface OtpProvider
{
    /** @return string identifiant de la demande @throws OtpUnavailable */
    public function send(string $phone, string $purpose): string;

    /** @throws OtpUnavailable */
    public function verify(string $requestId, string $code): bool;
}
