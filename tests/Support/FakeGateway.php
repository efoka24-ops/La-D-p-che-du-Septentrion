<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Integrations\Payments\GatewayTransaction;
use App\Integrations\Payments\PaymentGateway;
use App\Integrations\Payments\PaymentUnavailable;

/** Passerelle apisungku simulée : les paiements restent « PROCESSING » jusqu'à complete() ou fail(). */
final class FakeGateway implements PaymentGateway
{
    public const SECRET = 'secret-webhook-de-test';

    /** @var array<string, array<string, mixed>> */
    public array $transactions = [];
    /** @var list<array<string, mixed>> */
    public array $deposits = [];
    public bool $down = false;

    public function deposit(int $amount, string $phone, ?string $operator, string $reference, string $message): GatewayTransaction
    {
        if ($this->down) {
            throw new PaymentUnavailable('passerelle injoignable');
        }
        foreach ($this->transactions as $t) {
            if ($t['reference'] === $reference) {
                return $this->toTransaction($t); // même référence : même transaction
            }
        }
        $id = 'tx-' . (count($this->transactions) + 1);
        $this->transactions[$id] = ['id' => $id, 'status' => 'PROCESSING', 'reference' => $reference, 'amount' => (string) $amount, 'provider' => $operator ?? 'MTN_MOMO_CMR', 'phone' => $phone];
        $this->deposits[] = $this->transactions[$id] + ['message' => $message];

        return $this->toTransaction($this->transactions[$id]);
    }

    public function status(string $id): GatewayTransaction
    {
        if ($this->down) {
            throw new PaymentUnavailable('passerelle injoignable');
        }

        return $this->toTransaction($this->transactions[$id] ?? throw new PaymentUnavailable('transaction inconnue'));
    }

    public function verifyNotification(string $body, string $timestamp, string $signature, int $now): bool
    {
        return (new \App\Integrations\Payments\ApisungkuClient('https://pay.exemple.test', 'sk_test', self::SECRET))->verifyNotification($body, $timestamp, $signature, $now);
    }

    public function complete(string $id): void
    {
        $this->transactions[$id]['status'] = 'COMPLETED';
    }

    public function fail(string $id): void
    {
        $this->transactions[$id]['status'] = 'FAILED';
    }

    public function lastId(): string
    {
        return (string) array_key_last($this->transactions);
    }

    /** Corps et en-têtes d'une notification signée comme celles d'apisungku. @return array{0: string, 1: array<string, string>} */
    public function notification(string $id, int $now, string $delivery = 'd-1', ?string $status = null): array
    {
        $t = $this->transactions[$id];
        $body = json_encode(['event' => 'deposit.' . strtolower($status ?? $t['status']), 'sentAt' => gmdate('c', $now), 'data' => ['id' => $id, 'type' => 'DEPOSIT', 'status' => $status ?? $t['status'], 'amount' => $t['amount'], 'reference' => $t['reference']]], JSON_THROW_ON_ERROR);
        $signature = 'sha256=' . hash_hmac('sha256', $now . '.' . $body, self::SECRET);

        return [$body, ['X-Apisungku-Delivery' => $delivery, 'X-Apisungku-Timestamp' => (string) $now, 'X-Apisungku-Signature' => $signature, 'Content-Type' => 'application/json']];
    }

    /** @param array<string, mixed> $t */
    private function toTransaction(array $t): GatewayTransaction
    {
        return new GatewayTransaction((string) $t['id'], (string) $t['status'], (string) $t['reference'], (int) $t['amount'], (string) $t['provider']);
    }
}
