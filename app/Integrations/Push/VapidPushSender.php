<?php

declare(strict_types=1);

namespace App\Integrations\Push;

/** Réveil d'un navigateur par le service de notification (Google, Mozilla, Apple…), en HTTPS, sans contenu. */
final class VapidPushSender implements PushSender
{
    public function __construct(private Vapid $vapid)
    {
    }

    public function wake(string $endpoint): string
    {
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: ' . $this->vapid->authorization($endpoint, time()), 'TTL: 21600', 'Urgency: high', 'Content-Length: 0'],
        ]);
        curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return match (true) {
            $status >= 200 && $status < 300 => self::SENT,
            $status === 404 || $status === 410 => self::GONE,
            default => self::FAILED,
        };
    }
}
