<?php

declare(strict_types=1);

namespace App\Integrations\Mail;

/** Un message d'un envoi en masse : texte brut obligatoire, HTML facultatif, en-têtes (List-Unsubscribe…). */
final class BulkMessage
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $text,
        public readonly string $html = '',
        public readonly array $headers = [],
    ) {
    }
}
