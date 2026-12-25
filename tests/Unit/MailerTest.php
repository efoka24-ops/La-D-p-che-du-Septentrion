<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Common\Config;
use App\Common\Mail\LogMailer;
use App\Common\Mail\Mailer;
use App\Common\Mail\SmtpMailer;
use App\Kernel;
use PHPUnit\Framework\TestCase;

/** Envoi réel par SMTP dès que MAIL_HOST est renseigné ; sinon journal local. */
final class MailerTest extends TestCase
{
    public function testSmtpIsUsedWhenConfigured(): void
    {
        $base = ['APP_ENV' => 'test', 'APP_KEY' => str_repeat('ab', 32), 'DB_DRIVER' => 'sqlite'];
        self::assertInstanceOf(LogMailer::class, Kernel::container(new Config($base))->get(Mailer::class));
        self::assertInstanceOf(SmtpMailer::class, Kernel::container(new Config($base + ['MAIL_HOST' => 'smtp.exemple.test']))->get(Mailer::class));
    }
}
