<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Rbac\Roles;
use App\Common\Time;
use DateTimeImmutable;
use PDO;

/**
 * Virements Entreprise (US12, scénario 13, SC-006) : enregistrés par le commercial seul, justificatif obligatoire
 * gardé hors de la racine web, abonnement ouvert ou prolongé dans la même transaction, audit ; jamais modifiés,
 * seulement annulés avec motif (la ligne reste).
 */
final class BankTransfers
{
    public const MAX_PROOF = 5 * 1024 * 1024;
    private const TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit, private Receipts $receipts, private string $proofDir)
    {
    }

    /**
     * @param array<string, mixed> $input email, bank_reference, amount, starts_on, ends_on (jours au Cameroun), accounts
     * @return int identifiant du paiement
     */
    public function record(CurrentUser $user, array $input, string $proofTmp, string $clientName): int
    {
        if (!$user->has(Roles::COMMERCIAL) || !$user->can('monetisation.manage')) {
            throw new SubscriptionRefused('forbidden');
        }
        if ($proofTmp === '' || !is_file($proofTmp)) {
            throw new SubscriptionRefused('proof_required');
        }
        if ((int) filesize($proofTmp) > self::MAX_PROOF) {
            throw new SubscriptionRefused('proof_size');
        }
        $ext = self::sniff($proofTmp) ?? throw new SubscriptionRefused('proof_type');

        $stmt = $this->pdo->prepare("SELECT id FROM readers WHERE email = ? AND status = 'actif'");
        $stmt->execute([mb_strtolower(trim((string) ($input['email'] ?? '')))]);
        $holder = $stmt->fetchColumn();
        if ($holder === false) {
            throw new SubscriptionRefused('reader_unknown');
        }
        $reference = trim((string) ($input['bank_reference'] ?? ''));
        if ($reference === '' || mb_strlen($reference) > 80) {
            throw new SubscriptionRefused('bank_reference');
        }
        $amount = trim((string) ($input['amount'] ?? ''));
        if (!ctype_digit($amount) || (int) $amount <= 0 || (int) $amount > 1_000_000_000) {
            throw new SubscriptionRefused('amount');
        }
        $startsOn = self::day((string) ($input['starts_on'] ?? ''));
        $endsOn = self::day((string) ($input['ends_on'] ?? ''));
        if ($startsOn === null || $endsOn === null || $endsOn < $startsOn) {
            throw new SubscriptionRefused('dates');
        }
        $accounts = trim((string) ($input['accounts'] ?? ''));
        if (!ctype_digit($accounts) || (int) $accounts < 1 || (int) $accounts > 1000) {
            throw new SubscriptionRefused('accounts');
        }
        $plan = $this->pdo->query("SELECT id FROM plans WHERE code = 'entreprise'")->fetchColumn();

        $name = $this->clock->now()->format('Ymd') . '-' . bin2hex(random_bytes(10)) . '.' . $ext;
        if (!is_dir($this->proofDir) && !mkdir($this->proofDir, 0750, true) && !is_dir($this->proofDir)) {
            throw new \RuntimeException('Dossier des justificatifs impossible à créer');
        }
        if (!copy($proofTmp, $this->proofDir . '/' . $name)) {
            throw new \RuntimeException('Justificatif impossible à enregistrer');
        }

        $now = $this->clock->stamp();
        $start = (string) Time::toUtc($startsOn . ' 00:00:00');
        $end = (string) Time::toUtc($endsOn . ' 23:59:59');
        $grace = Clock::parse($end)->modify('+' . Subscriptions::GRACE_DAYS . ' days')->format('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $existing = $this->pdo->prepare("SELECT id FROM subscriptions WHERE reader_id = ? AND plan_id = ? AND status IN ('active', 'en_grace', 'echue') ORDER BY id DESC LIMIT 1");
            $existing->execute([$holder, $plan]);
            $sub = $existing->fetchColumn();
            if ($sub === false) {
                $this->pdo->prepare(
                    "INSERT INTO subscriptions (reader_id, plan_id, period, trial, amount, max_accounts, starts_at, ends_at, grace_until, status, created_at, updated_at)
                     VALUES (?, ?, 'an', 0, ?, ?, ?, ?, ?, 'active', ?, ?)"
                )->execute([$holder, $plan, (int) $amount, (int) $accounts, $start, $end, $grace, $now, $now]);
                $sub = (int) $this->pdo->lastInsertId();
            } else {
                $this->pdo->prepare(
                    "UPDATE subscriptions SET amount = ?, max_accounts = ?, ends_at = ?, grace_until = ?, status = 'active', invoice_notice_sent_at = NULL, updated_at = ? WHERE id = ?"
                )->execute([(int) $amount, (int) $accounts, $end, $grace, $now, $sub]);
            }
            $this->pdo->prepare(
                "INSERT INTO payments (subscription_id, method, purpose, reference, bank_reference, amount, status, period_start, period_end, recorded_by, proof_path, confirmed_at, created_at, updated_at)
                 VALUES (?, 'virement', 'virement', ?, ?, ?, 'confirme', ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$sub, 'dds-vir-' . bin2hex(random_bytes(10)), $reference, (int) $amount, $start, $end, $user->id, $name, $now, $now, $now]);
            $id = (int) $this->pdo->lastInsertId();
            $this->audit->record($user->id, AuditLog::ABONNEMENT, 'virement.enregistre', 'payment', $id, ['bank_reference', 'amount', 'period', 'accounts', 'proof']);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            @unlink($this->proofDir . '/' . $name);
            throw $e;
        }
        $this->receipts->send($id);

        return $id;
    }

    public function cancel(CurrentUser $user, int $id, string $reason): void
    {
        if (!$user->has(Roles::COMMERCIAL) || !$user->can('monetisation.manage')) {
            throw new SubscriptionRefused('forbidden');
        }
        $payment = $this->find($id) ?? throw new SubscriptionRefused('payment_unknown');
        $reason = trim($reason);
        if ($reason === '') {
            throw new SubscriptionRefused('reason_required');
        }
        if ($payment['status'] === 'annule') {
            throw new SubscriptionRefused('already_cancelled');
        }
        $now = $this->clock->stamp();
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("UPDATE payments SET status = 'annule', cancelled_at = ?, cancelled_by = ?, cancel_reason = ?, updated_at = ? WHERE id = ?")
                ->execute([$now, $user->id, mb_substr($reason, 0, 500), $now, $id]);
            // Période revenue au dernier virement encore valable, sinon accès fermé
            $other = $this->pdo->prepare("SELECT MAX(period_end) FROM payments WHERE subscription_id = ? AND status = 'confirme' AND id <> ?");
            $other->execute([$payment['subscription_id'], $id]);
            $end = $other->fetchColumn();
            if ($end && (string) $end > $now) {
                $grace = Clock::parse((string) $end)->modify('+' . Subscriptions::GRACE_DAYS . ' days')->format('Y-m-d H:i:s');
                $this->pdo->prepare('UPDATE subscriptions SET ends_at = ?, grace_until = ?, updated_at = ? WHERE id = ?')->execute([$end, $grace, $now, $payment['subscription_id']]);
            } else {
                $this->pdo->prepare("UPDATE subscriptions SET status = 'echue', updated_at = ? WHERE id = ?")->execute([$now, $payment['subscription_id']]);
            }
            $this->audit->record($user->id, AuditLog::ABONNEMENT, 'virement.annule', 'payment', $id, ['status', 'cancel_reason']);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Justificatif à télécharger : chemin et type. @return array{path: string, type: string}|null */
    public function proof(int $id): ?array
    {
        $payment = $this->find($id);
        if ($payment === null || !$payment['proof_path'] || !preg_match('/^[0-9]{8}-[a-f0-9]{20}\.(pdf|jpg|png|webp)$/', (string) $payment['proof_path'], $m)) {
            return null;
        }
        $path = $this->proofDir . '/' . $payment['proof_path'];

        return is_file($path) ? ['path' => $path, 'type' => self::TYPES[$m[1]]] : null;
    }

    /** @return array<string, mixed>|null */
    private function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM payments WHERE id = ? AND method = 'virement'");
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    private static function day(string $value): ?string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /** Type réel d'après les premiers octets (le nom donné par le navigateur n'est pas cru). */
    private static function sniff(string $path): ?string
    {
        $head = (string) file_get_contents($path, false, null, 0, 16);

        return match (true) {
            str_starts_with($head, '%PDF-') => 'pdf',
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'png',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }
}
