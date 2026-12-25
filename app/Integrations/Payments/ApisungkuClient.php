<?php

declare(strict_types=1);

namespace App\Integrations\Payments;

/**
 * Client d'apisungku (branche preprod) :
 *   POST {url}/v1/deposits          {amount, currency, phoneNumber, provider?, reference, description, customerMessage}
 *   GET  {url}/v1/transactions/{id} statut à jour (filet de sécurité si une notification se perd)
 * Clé du projet dans l'en-tête X-Api-Key. Notifications signées : X-Apisungku-Timestamp et
 * X-Apisungku-Signature = « sha256= » + HMAC-SHA256(secret, horodatage . "." . corps brut).
 */
final class ApisungkuClient implements PaymentGateway
{
    public const TOLERANCE = 300;

    public function __construct(private string $baseUrl, private string $apiKey, private string $webhookSecret, private int $timeoutSeconds = 15)
    {
    }

    public function deposit(int $amount, string $phone, ?string $operator, string $reference, string $message): GatewayTransaction
    {
        $body = array_filter([
            'amount' => (string) $amount,
            'currency' => 'XAF',
            'phoneNumber' => $phone,
            'provider' => $operator,
            'reference' => $reference,
            'description' => 'La Depeche du Septentrion ' . $reference,
            'customerMessage' => mb_substr($message, 0, 22),
        ], fn ($v) => $v !== null && $v !== '');

        return $this->transaction($this->call('POST', '/v1/deposits', $body));
    }

    public function status(string $id): GatewayTransaction
    {
        return $this->transaction($this->call('GET', '/v1/transactions/' . rawurlencode($id)));
    }

    public function verifyNotification(string $body, string $timestamp, string $signature, int $now): bool
    {
        if ($this->webhookSecret === '' || !ctype_digit($timestamp) || abs($now - (int) $timestamp) > self::TOLERANCE) {
            return false;
        }

        return hash_equals('sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $this->webhookSecret), $signature);
    }

    /** @param array<string, mixed> $data */
    private function transaction(array $data): GatewayTransaction
    {
        if (!isset($data['id'], $data['status']) || !is_string($data['id'])) {
            throw new PaymentUnavailable('Réponse apisungku sans identifiant ni statut');
        }

        return new GatewayTransaction($data['id'], (string) $data['status'], (string) ($data['reference'] ?? ''), (int) round((float) ($data['amount'] ?? 0)), (string) ($data['provider'] ?? ''));
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        if ($this->baseUrl === '' || $this->apiKey === '') {
            throw new PaymentUnavailable('APISUNGKU_URL ou APISUNGKU_KEY absent');
        }
        $ch = curl_init(rtrim($this->baseUrl, '/') . $path);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Api-Key: ' . $this->apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 5,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new PaymentUnavailable("apisungku injoignable : $error");
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data) || $status >= 400) {
            $code = is_array($data) ? (string) ($data['code'] ?? $data['message'] ?? '') : '';
            throw new PaymentUnavailable(trim("apisungku a répondu HTTP $status $code"));
        }

        return $data;
    }
}
