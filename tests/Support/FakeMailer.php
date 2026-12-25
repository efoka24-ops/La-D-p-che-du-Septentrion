<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Common\Mail\Mailer;

final class FakeMailer implements Mailer
{
    /** @var list<array{to:string, subject:string, body:string}> */
    public array $messages = [];

    public function send(string $to, string $subject, string $body): void
    {
        $this->messages[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $to = array_column($this->messages, 'to');
        sort($to);

        return array_values(array_unique($to));
    }
}
