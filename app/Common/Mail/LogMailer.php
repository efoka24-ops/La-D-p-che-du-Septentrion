<?php

declare(strict_types=1);

namespace App\Common\Mail;

/**
 * En attendant l'envoi réel (PHPMailer et les limites d'envoi de Camoo, T006),
 * les e-mails sont écrits dans storage/logs/mail.log.
 */
final class LogMailer implements Mailer
{
    public function __construct(private string $file, private string $from)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        $entry = sprintf("=== %s\nDe : %s\nÀ : %s\nObjet : %s\n\n%s\n\n", gmdate('c'), $this->from, $to, $subject, $body);
        file_put_contents($this->file, $entry, FILE_APPEND | LOCK_EX);
    }
}
