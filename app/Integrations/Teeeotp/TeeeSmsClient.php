<?php

declare(strict_types=1);

namespace App\Integrations\Teeeotp;

/**
 * SMS libres par teeeotp : POST /v1/sms {phone, message} avec l'en-tête X-Api-Key (comme KoliGo).
 * Sans clé, les messages sont écrits dans un journal au lieu d'être envoyés.
 */
final class TeeeSmsClient implements SmsSender
{
    public function __construct(private string $baseUrl, private string $apiKey, private string $logFile, private int $timeoutSeconds = 8)
    {
    }

    public function send(string $phone, string $message): bool
    {
        $message = mb_substr($message, 0, 480);
        if ($this->apiKey === '') {
            @file_put_contents($this->logFile, gmdate('c') . "\t" . substr($phone, 0, 7) . "…\t" . str_replace("\n", ' ', $message) . "\n", FILE_APPEND | LOCK_EX);

            return false;
        }
        $ch = curl_init(rtrim($this->baseUrl, '/') . '/v1/sms');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['phone' => $phone, 'message' => $message], JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Api-Key: ' . $this->apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        $ok = curl_exec($ch) !== false && (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) < 300;
        curl_close($ch);

        return $ok;
    }
}
