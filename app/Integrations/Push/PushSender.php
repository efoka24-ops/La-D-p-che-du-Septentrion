<?php

declare(strict_types=1);

namespace App\Integrations\Push;

/**
 * Notification web sans contenu chiffré (T083) : le navigateur est seulement réveillé, puis le
 * service worker lit la dernière alerte dans un fichier statique. Pas de bibliothèque de chiffrement.
 */
interface PushSender
{
    public const SENT = 'sent';
    public const GONE = 'gone'; // abonnement expiré ou retiré : à supprimer
    public const FAILED = 'failed';

    /** @return self::SENT|self::GONE|self::FAILED */
    public function wake(string $endpoint): string;
}
