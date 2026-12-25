<?php

declare(strict_types=1);

namespace App\Integrations\Teeeotp;

/** SMS d'information (reçus, rappels, préavis) envoyés par teeeotp. Un échec n'interrompt jamais l'opération. */
interface SmsSender
{
    public function send(string $phone, string $message): bool;
}
