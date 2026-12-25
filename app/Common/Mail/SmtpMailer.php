<?php

declare(strict_types=1);

namespace App\Common\Mail;

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/** Envoi réel par le serveur de messagerie de l'hébergement (noreply@trugroup.cm), en texte brut UTF-8. */
final class SmtpMailer implements Mailer
{
    public function __construct(
        private string $host,
        private int $port,
        private string $encryption, // ssl (465), tls (587) ou vide
        private string $username,
        private string $password,
        private string $from,
        private string $fromName = 'La Dépêche du Septentrion',
        private ?string $failureLog = null,
    ) {
    }

    public function send(string $to, string $subject, string $body): void
    {
        $mail = $this->mailer();
        try {
            $mail->addAddress($to);
            $mail->Subject = $subject;
            $mail->Body = $body;
            $mail->send();
        } catch (MailerException $e) {
            // L'action de l'utilisateur ne doit pas échouer pour un e-mail ; l'échec est noté sans le contenu
            if ($this->failureLog !== null) {
                @file_put_contents($this->failureLog, sprintf("%s échec d'envoi à %s : %s\n", gmdate('c'), $to, $mail->ErrorInfo), FILE_APPEND | LOCK_EX);
            }
        }
    }

    /** Vérifie la connexion et l'identification, sans rien envoyer. */
    public function check(): bool
    {
        $mail = $this->mailer();
        try {
            $ok = $mail->smtpConnect();
            $mail->smtpClose();

            return $ok;
        } catch (MailerException) {
            return false;
        }
    }

    private function mailer(): PHPMailer
    {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $this->host;
        $mail->Port = $this->port;
        $mail->SMTPAuth = true;
        $mail->Username = $this->username;
        $mail->Password = $this->password;
        $mail->SMTPSecure = in_array($this->encryption, ['ssl', 'tls'], true) ? $this->encryption : '';
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Timeout = 15;
        $mail->setFrom($this->from, $this->fromName);
        $mail->isHTML(false);

        return $mail;
    }
}
