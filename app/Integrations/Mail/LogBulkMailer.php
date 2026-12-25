<?php

declare(strict_types=1);

namespace App\Integrations\Mail;

/** Sans serveur SMTP configuré (poste de développement) : les lettres sont écrites dans un journal. */
final class LogBulkMailer implements BulkMailer
{
    public function __construct(private string $file)
    {
    }

    public function sendBatch(array $messages): array
    {
        foreach ($messages as $m) {
            @file_put_contents($this->file, sprintf("[%s] À : %s\nSujet : %s\n\n%s\n\n", gmdate('c'), $m->to, $m->subject, $m->text), FILE_APPEND | LOCK_EX);
        }

        return array_fill(0, count($messages), null);
    }
}
