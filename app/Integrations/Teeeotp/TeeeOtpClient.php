<?php

declare(strict_types=1);

namespace App\Integrations\Teeeotp;

/**
 * Client du service commun teeeotp (https://trugroup.cm/teeeotp).
 *   POST /v1/otp/send   {phone, purpose, length}  -> {requestId, expiresIn, status}
 *   POST /v1/otp/verify {requestId, code}         -> {valid, reason?, attemptsLeft?}
 * Authentification par l'en-tête X-Api-Key.
 */
final class TeeeOtpClient implements OtpProvider
{
    public function __construct(private string $baseUrl, private string $apiKey, private int $timeoutSeconds = 8)
    {
    }

    public function send(string $phone, string $purpose): string
    {
        $data = $this->post('/v1/otp/send', ['phone' => $phone, 'purpose' => $purpose, 'length' => 6]);
        if (!isset($data['requestId']) || !is_string($data['requestId'])) {
            throw new OtpUnavailable('Réponse teeeotp sans identifiant de demande');
        }

        return $data['requestId'];
    }

    public function verify(string $requestId, string $code): bool
    {
        $data = $this->post('/v1/otp/verify', ['requestId' => $requestId, 'code' => $code]);

        return ($data['valid'] ?? false) === true;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        if ($this->apiKey === '') {
            throw new OtpUnavailable('TEEEOTP_API_KEY absent');
        }
        $ch = curl_init(rtrim($this->baseUrl, '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Api-Key: ' . $this->apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new OtpUnavailable("teeeotp injoignable : $error");
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new OtpUnavailable("Réponse teeeotp illisible (HTTP $status)");
        }
        // Un code faux répond 200 avec valid=false ; une erreur serveur ou de clé est une indisponibilité
        if ($status >= 500 || $status === 401 || $status === 403) {
            throw new OtpUnavailable("teeeotp a répondu HTTP $status");
        }

        return $data;
    }
}
