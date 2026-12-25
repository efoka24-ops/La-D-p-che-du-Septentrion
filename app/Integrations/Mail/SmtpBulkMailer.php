<?php

declare(strict_types=1);

namespace App\Integrations\Mail;

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

/** Premier prestataire : une connexion SMTP gardée ouverte pour tout le paquet. */
final class SmtpBulkMailer implements BulkMailer
{
    public function __construct(
        private string $host,
        private int $port,
        private string $encryption,
        private string $username,
        private string $password,
        private string $from,
        private string $fromName = 'La Dépêche du Septentrion',
    ) {
    }

    public function sendBatch(array $messages): array
    {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $this->host;
        $mail->Port = $this->port;
        $mail->SMTPSecure = $this->encryption;
        $mail->SMTPAuth = $this->username !== '';
        $mail->Username = $this->username;
        $mail->Password = $this->password;
        $mail->SMTPKeepAlive = true;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Timeout = 20;
        $results = [];
        try {
            $mail->setFrom($this->from, $this->fromName);
        } catch (MailerException $e) {
            return array_fill(0, count($messages), 'expéditeur refusé');
        }
        foreach ($messages as $message) {
            try {
                $mail->clearAllRecipients();
                $mail->clearCustomHeaders();
                $mail->addAddress($message->to);
                $mail->Subject = $message->subject;
                if ($message->html !== '') {
                    $mail->isHTML(true);
                    $mail->Body = $message->html;
                    $mail->AltBody = $message->text;
                } else {
                    $mail->isHTML(false);
                    $mail->Body = $message->text;
                    $mail->AltBody = '';
                }
                foreach ($message->headers as $name => $value) {
                    $mail->addCustomHeader($name, $value);
                }
                $mail->send();
                $results[] = null;
            } catch (MailerException $e) {
                $results[] = mb_substr($mail->ErrorInfo ?: $e->getMessage(), 0, 180);
                $mail->getSMTPInstance()->reset();
            }
        }
        $mail->smtpClose();

        return $results;
    }
}
