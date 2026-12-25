<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Integrations\Mail\BulkMailer;
use App\Integrations\Mail\BulkMessage;

/** Prestataire d'envoi en masse simulé : garde les messages ; certaines adresses peuvent échouer. */
final class FakeBulkMailer implements BulkMailer
{
    /** @var list<BulkMessage> */
    public array $messages = [];
    /** @var list<string> */
    public array $failing = [];
    public int $batches = 0;

    public function sendBatch(array $messages): array
    {
        $this->batches++;
        $results = [];
        foreach ($messages as $m) {
            if (in_array($m->to, $this->failing, true)) {
                $results[] = 'boîte refusée';
                continue;
            }
            $this->messages[] = $m;
            $results[] = null;
        }

        return $results;
    }

    /** @return list<BulkMessage> */
    public function to(string $email): array
    {
        return array_values(array_filter($this->messages, fn (BulkMessage $m) => $m->to === $email));
    }
}
