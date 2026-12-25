<?php

declare(strict_types=1);

namespace App\Integrations\Mail;

/**
 * Envoi en masse (T081) : lettres d'information. Un prestataire par implémentation ; le premier est
 * le serveur SMTP de l'hébergement, par paquets, cadencé par la file de jobs.
 */
interface BulkMailer
{
    /**
     * @param list<BulkMessage> $messages
     * @return list<?string> pour chaque message, null si parti, sinon la raison de l'échec
     */
    public function sendBatch(array $messages): array;
}
