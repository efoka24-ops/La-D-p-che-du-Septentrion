<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

use App\Common\Auth\Users;
use App\Common\Clock;
use App\Common\Mail\Mailer;
use App\Common\Rbac\Roles;
use App\Common\Time;
use App\Integrations\Payments\GatewayTransaction;
use App\Integrations\Payments\PaymentGateway;
use App\Integrations\Payments\PaymentUnavailable;
use App\Integrations\Teeeotp\SmsSender;
use DateTimeImmutable;
use PDO;

/**
 * Abonnements (US12, FR-012, FR-018, SC-006). Aucun accès payant sans paiement confirmé : un abonnement
 * ne s'ouvre qu'après lecture du statut auprès de la passerelle, jamais sur la seule foi d'une notification.
 * Renouvellement : demande de paiement à J-3 à valider sur le téléphone (aucun prélèvement), rappel à J0,
 * 3 jours de grâce. Essai Intégral de 7 jours, une fois par numéro, sans paiement automatique.
 */
final class Subscriptions
{
    public const GRACE_DAYS = 3;
    public const REQUEST_DAYS = 3;
    public const INVOICE_DAYS = 30;
    public const ARCHIVE_MONTHS = 12;
    private const MESSAGE = 'Abonnement La Depeche';

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private PaymentGateway $gateway,
        private Plans $plans,
        private Receipts $receipts,
        private Mailer $mailer,
        private SmsSender $sms,
        private Users $users,
        private string $appKey,
        private string $appUrl,
    ) {
    }

    /** Droits du lecteur, ou null sans abonnement en cours. */
    public function access(int $readerId): ?Access
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.*, p.code, p.daily_pdf, p.archives, p.ad_free FROM subscriptions s JOIN plans p ON p.id = s.plan_id
             WHERE (s.reader_id = ? OR s.id IN (SELECT subscription_id FROM subscription_members WHERE reader_id = ?))
               AND s.status IN ('essai', 'active', 'en_grace', 'resiliee') ORDER BY s.ends_at DESC"
        );
        $stmt->execute([$readerId, $readerId]);
        $now = $this->clock->stamp();
        foreach ($stmt->fetchAll() as $s) {
            if ($now < $this->accessEnd($s)) {
                return new Access(
                    (int) $s['id'], (string) $s['code'], (string) $s['status'], (bool) $s['trial'], (bool) $s['daily_pdf'],
                    (bool) $s['archives'], (bool) $s['ad_free'], (string) $s['ends_at'], (int) $s['reader_id'] === $readerId,
                );
            }
        }

        return null;
    }

    /** @param array<string, mixed> $article ligne de « articles » */
    public function canRead(array $article, ?int $readerId): bool
    {
        if (!(bool) $article['paid']) {
            return true;
        }
        $access = $readerId === null ? null : $this->access($readerId);
        if ($access === null) {
            return false;
        }

        return !self::isArchive($article, $this->clock->now()) || $access->archives;
    }

    /** Article payant de plus de 12 mois : formule Intégral ou Entreprise (US12, scénario 11). @param array<string, mixed> $article */
    public static function isArchive(array $article, DateTimeImmutable $now): bool
    {
        $published = ($article['origin'] ?? '') === 'repris' && !empty($article['original_published_at']) ? $article['original_published_at'] : $article['first_published_at'];

        return $published !== null && (string) $published < $now->modify('-' . self::ARCHIVE_MONTHS . ' months')->format('Y-m-d H:i:s');
    }

    public function startTrial(int $readerId): int
    {
        $reader = $this->reader($readerId);
        if (($reader['phone_verified_at'] ?? null) === null) {
            throw new SubscriptionRefused('phone_unverified');
        }
        $hash = $this->phoneHash((string) $reader['phone']);
        $used = $this->pdo->prepare('SELECT COUNT(*) FROM trial_phones WHERE phone_hash = ?');
        $used->execute([$hash]);
        if ((int) $used->fetchColumn() > 0 || ($reader['trial_used_at'] ?? null) !== null) {
            throw new SubscriptionRefused('trial_used');
        }
        if ($this->access($readerId) !== null) {
            throw new SubscriptionRefused('already_subscribed');
        }
        $plan = $this->plans->plan('integral') ?? throw new SubscriptionRefused('plan_unknown');
        $now = $this->clock->stamp();
        $ends = $this->clock->now()->modify('+' . (int) $plan['trial_days'] . ' days')->format('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "INSERT INTO subscriptions (reader_id, plan_id, period, trial, amount, max_accounts, starts_at, ends_at, grace_until, status, created_at, updated_at)
                 VALUES (?, ?, 'mois', 1, 0, ?, ?, ?, ?, 'essai', ?, ?)"
            )->execute([$readerId, $plan['id'], $plan['max_accounts'], $now, $ends, $ends, $now, $now]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO trial_phones (phone_hash, used_at) VALUES (?, ?)')->execute([$hash, $now]);
            $this->pdo->prepare('UPDATE readers SET trial_used_at = ? WHERE id = ?')->execute([$now, $readerId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $id;
    }

    /**
     * Souscription Mobile Money : abonnement et paiement « en attente », puis demande à la passerelle.
     *
     * @return int identifiant du paiement
     */
    public function subscribe(int $readerId, string $plan, string $period, ?string $operator = null): int
    {
        $reader = $this->reader($readerId);
        if (($reader['phone_verified_at'] ?? null) === null) {
            throw new SubscriptionRefused('phone_unverified');
        }
        $row = $this->plans->plan($plan) ?? throw new SubscriptionRefused('plan_unknown');
        if ($row['payment'] !== 'mobile_money') {
            throw new SubscriptionRefused('plan_unavailable');
        }
        if (!in_array($period, ['mois', 'an'], true)) {
            throw new SubscriptionRefused('period');
        }
        $operator = $operator === '' ? null : $operator;
        if ($operator !== null && !array_key_exists($operator, PaymentGateway::OPERATORS)) {
            throw new SubscriptionRefused('operator');
        }
        $current = $this->access($readerId);
        if ($current !== null && !$current->trial) {
            throw new SubscriptionRefused('already_subscribed');
        }
        $amount = $this->plans->price($plan, $period) ?? throw new SubscriptionRefused('price_missing');

        $now = $this->clock->stamp();
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "INSERT INTO subscriptions (reader_id, plan_id, period, trial, amount, max_accounts, status, created_at, updated_at)
                 VALUES (?, ?, ?, 0, ?, ?, 'en_attente', ?, ?)"
            )->execute([$readerId, $row['id'], $period, $amount, $row['max_accounts'], $now, $now]);
            $subscription = (int) $this->pdo->lastInsertId();
            $payment = $this->newPayment($subscription, 'souscription', $amount, (string) $reader['phone'], $operator, 'sub');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        try {
            $this->request($payment, $amount, (string) $reader['phone'], $operator);
        } catch (PaymentUnavailable) {
            $this->fail($payment);
            throw new SubscriptionRefused('gateway_unavailable');
        }

        return $payment;
    }

    /**
     * Statut d'un paiement lu auprès de la passerelle ; ouvre ou prolonge l'abonnement s'il est abouti.
     *
     * @return string en_attente, confirme, echoue (ou annule)
     */
    public function check(int $paymentId): string
    {
        $payment = $this->payment($paymentId);
        if ($payment === null) {
            return 'echoue';
        }
        if ($payment['status'] !== 'en_attente' || $payment['gateway_id'] === null) {
            return (string) $payment['status'];
        }
        try {
            $tx = $this->gateway->status((string) $payment['gateway_id']);
        } catch (PaymentUnavailable) {
            return 'en_attente';
        }
        $this->pdo->prepare('UPDATE payments SET checked_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $paymentId]);
        if ($tx->completed() && $tx->reference === $payment['reference'] && $tx->amount === (int) $payment['amount']) {
            return $this->confirm($payment, $tx) ? 'confirme' : (string) ($this->payment($paymentId)['status'] ?? 'en_attente');
        }
        if ($tx->failed()) {
            $this->fail($paymentId);

            return 'echoue';
        }

        return 'en_attente';
    }

    /**
     * Notification de la passerelle : signature et fraîcheur vérifiées, doublons ignorés, puis statut relu.
     *
     * @param array<string, string> $headers
     * @return int code HTTP de la réponse
     */
    public function notification(string $body, array $headers): int
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $timestamp = (string) ($headers['x-apisungku-timestamp'] ?? '');
        $signature = (string) ($headers['x-apisungku-signature'] ?? '');
        $delivery = (string) ($headers['x-apisungku-delivery'] ?? '');
        if (!$this->gateway->verifyNotification($body, $timestamp, $signature, $this->clock->now()->getTimestamp())) {
            return 401;
        }
        if ($delivery === '' || strlen($delivery) > 64) {
            return 400;
        }
        $seen = $this->pdo->prepare('SELECT COUNT(*) FROM payment_notifications WHERE delivery_id = ?');
        $seen->execute([$delivery]);
        if ((int) $seen->fetchColumn() > 0) {
            return 200; // déjà reçue : aucun effet
        }
        $this->pdo->prepare('INSERT INTO payment_notifications (delivery_id, received_at) VALUES (?, ?)')->execute([$delivery, $this->clock->stamp()]);
        $decoded = json_decode($body, true);
        $data = is_array($decoded) ? ($decoded['data'] ?? null) : null;
        if (!is_array($data)) {
            return 200;
        }
        $stmt = $this->pdo->prepare('SELECT id FROM payments WHERE gateway_id = ? OR reference = ?');
        $stmt->execute([(string) ($data['id'] ?? ''), (string) ($data['reference'] ?? '')]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $this->check((int) $id);
        }

        return 200;
    }

    public function addMember(int $holderId, string $email): void
    {
        $sub = $this->held($holderId) ?? throw new SubscriptionRefused('not_holder');
        $stmt = $this->pdo->prepare("SELECT id FROM readers WHERE email = ? AND status = 'actif'");
        $stmt->execute([mb_strtolower(trim($email))]);
        $member = $stmt->fetchColumn();
        if ($member === false) {
            throw new SubscriptionRefused('member_unknown');
        }
        $member = (int) $member;
        if ($member === $holderId) {
            throw new SubscriptionRefused('member_self');
        }
        $max = $sub['max_accounts'] ?? $sub['plan_max'];
        if ($max !== null && 1 + $this->memberCount((int) $sub['id']) >= (int) $max) {
            throw new SubscriptionRefused('member_limit');
        }
        if ($this->access($member) !== null) {
            throw new SubscriptionRefused('member_taken');
        }
        $this->pdo->prepare('INSERT INTO subscription_members (subscription_id, reader_id, added_at) VALUES (?, ?, ?)')
            ->execute([$sub['id'], $member, $this->clock->stamp()]);
    }

    public function removeMember(int $holderId, int $memberId): void
    {
        $sub = $this->held($holderId) ?? throw new SubscriptionRefused('not_holder');
        $this->pdo->prepare('DELETE FROM subscription_members WHERE subscription_id = ? AND reader_id = ?')->execute([$sub['id'], $memberId]);
    }

    /** @return list<array<string, mixed>> */
    public function members(int $subscriptionId): array
    {
        $stmt = $this->pdo->prepare('SELECT r.id, r.name, r.email, m.added_at FROM subscription_members m JOIN readers r ON r.id = m.reader_id WHERE m.subscription_id = ? ORDER BY m.added_at');
        $stmt->execute([$subscriptionId]);

        return $stmt->fetchAll();
    }

    /** Abonnement en cours tenu par le titulaire, formule comprise. @return array<string, mixed>|null */
    public function held(int $holderId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.*, p.code, p.name_fr, p.name_en, p.max_accounts AS plan_max, p.payment FROM subscriptions s JOIN plans p ON p.id = s.plan_id
             WHERE s.reader_id = ? AND s.status IN ('essai', 'active', 'en_grace', 'resiliee') ORDER BY s.ends_at DESC"
        );
        $stmt->execute([$holderId]);
        $now = $this->clock->stamp();
        foreach ($stmt->fetchAll() as $s) {
            if ($now < $this->accessEnd($s)) {
                return $s;
            }
        }

        return null;
    }

    /** Paiements confirmés du titulaire (reçus). @return list<array<string, mixed>> */
    public function receipts(int $holderId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pay.*, p.name_fr, p.name_en FROM payments pay JOIN subscriptions s ON s.id = pay.subscription_id JOIN plans p ON p.id = s.plan_id
             WHERE s.reader_id = ? AND pay.status = 'confirme' ORDER BY pay.confirmed_at DESC"
        );
        $stmt->execute([$holderId]);

        return $stmt->fetchAll();
    }

    /** Paiement dont le lecteur est titulaire, ou null. @return array<string, mixed>|null */
    public function paymentOf(int $readerId, int $paymentId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT pay.*, s.reader_id, s.period AS sub_period, p.code, p.name_fr, p.name_en FROM payments pay JOIN subscriptions s ON s.id = pay.subscription_id
             JOIN plans p ON p.id = s.plan_id WHERE pay.id = ? AND s.reader_id = ?'
        );
        $stmt->execute([$paymentId, $readerId]);

        return $stmt->fetch() ?: null;
    }

    /** Résiliation : accès gardé jusqu'à la fin de la période payée, aucun renouvellement, pas de grâce. */
    public function cancel(int $holderId): void
    {
        $sub = $this->held($holderId);
        if ($sub === null || $sub['status'] === 'resiliee') {
            throw new SubscriptionRefused('nothing_to_cancel');
        }
        $now = $this->clock->stamp();
        $this->pdo->prepare("UPDATE subscriptions SET status = 'resiliee', cancelled_at = ?, updated_at = ? WHERE id = ?")->execute([$now, $now, $sub['id']]);
        $this->pdo->prepare("UPDATE renewal_requests SET status = 'expiree' WHERE subscription_id = ? AND status = 'envoyee'")->execute([$sub['id']]);
    }

    /**
     * Passage du cron : fins d'essai, demandes à J-3, rappels à J0, grâce, échéances, prévenance Entreprise à J-30.
     *
     * @return array<string, int>
     */
    public function runRenewals(): array
    {
        $done = ['essais' => 0, 'demandes' => 0, 'rappels' => 0, 'graces' => 0, 'echues' => 0, 'factures' => 0];
        $now = $this->clock->stamp();

        // Fins d'essai : aucun paiement automatique, une offre par e-mail
        $trials = $this->pdo->prepare("SELECT s.*, r.email, r.lang FROM subscriptions s LEFT JOIN readers r ON r.id = s.reader_id WHERE s.status = 'essai' AND s.ends_at <= ?");
        $trials->execute([$now]);
        foreach ($trials->fetchAll() as $s) {
            $this->setStatus((int) $s['id'], 'echue');
            if ($s['email'] && $s['trial_offer_sent_at'] === null) {
                $en = $s['lang'] === 'en';
                $this->mailer->send((string) $s['email'], $en ? 'Your free trial has ended' : 'Votre essai gratuit est terminé', ($en
                    ? "Your 7-day trial of the Complete plan has ended. Nothing has been charged.\n\nKeep reading La Dépêche du Septentrion: "
                    : "Votre essai de 7 jours de la formule Intégral est terminé. Rien n’a été prélevé.\n\nContinuez à lire La Dépêche du Septentrion : ")
                    . rtrim($this->appUrl, '/') . ($en ? '/en/subscribe' : '/abonnement') . "\n");
            }
            $this->pdo->prepare('UPDATE subscriptions SET trial_offer_sent_at = COALESCE(trial_offer_sent_at, ?) WHERE id = ?')->execute([$now, $s['id']]);
            $done['essais']++;
        }

        // Résiliations arrivées à leur fin
        $this->pdo->prepare("UPDATE subscriptions SET status = 'echue', updated_at = ? WHERE status = 'resiliee' AND ends_at <= ?")->execute([$now, $now]);

        $subs = $this->pdo->query(
            "SELECT s.*, p.code, p.payment, p.name_fr, p.name_en, r.phone, r.email, r.lang FROM subscriptions s JOIN plans p ON p.id = s.plan_id
             LEFT JOIN readers r ON r.id = s.reader_id WHERE s.status IN ('active', 'en_grace') AND s.trial = 0"
        )->fetchAll();
        foreach ($subs as $s) {
            $ends = (string) $s['ends_at'];
            if ($now >= (string) $s['grace_until']) {
                $this->setStatus((int) $s['id'], 'echue');
                $this->pdo->prepare("UPDATE renewal_requests SET status = 'expiree' WHERE subscription_id = ? AND status = 'envoyee'")->execute([$s['id']]);
                $done['echues']++;
                continue;
            }
            if ($now >= $ends && $s['status'] === 'active') {
                $this->setStatus((int) $s['id'], 'en_grace');
                $done['graces']++;
            }
            if ($s['payment'] === 'virement') {
                if ($s['invoice_notice_sent_at'] === null && $now >= Clock::parse($ends)->modify('-' . self::INVOICE_DAYS . ' days')->format('Y-m-d H:i:s')) {
                    $this->invoiceNotice($s);
                    $done['factures']++;
                }
                continue;
            }
            if ($s['phone'] === null) {
                continue; // compte supprimé : rien à demander
            }
            if ($now >= Clock::parse($ends)->modify('-' . self::REQUEST_DAYS . ' days')->format('Y-m-d H:i:s')) {
                $done['demandes'] += $this->requestRenewal($s);
            }
            if (Time::local($now, 'Y-m-d') >= Time::local($ends, 'Y-m-d')) {
                $done['rappels'] += $this->remind($s);
            }
        }

        return $done;
    }

    /** Filet de sécurité (cron) : relit auprès de la passerelle les paiements en attente dont la notification manque. */
    public function reconcile(int $limit = 50): int
    {
        $now = $this->clock->now();
        $stmt = $this->pdo->prepare(
            "SELECT id FROM payments WHERE status = 'en_attente' AND gateway_id IS NOT NULL AND created_at >= ? AND created_at <= ?
             AND (checked_at IS NULL OR checked_at <= ?) ORDER BY id LIMIT " . max(1, $limit)
        );
        $stmt->execute([
            $now->modify('-7 days')->format('Y-m-d H:i:s'),
            $now->modify('-1 minute')->format('Y-m-d H:i:s'),
            $now->modify('-4 minutes')->format('Y-m-d H:i:s'),
        ]);
        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->check((int) $id);
            $count++;
        }

        return $count;
    }

    /** @param array<string, mixed> $s */
    private function requestRenewal(array $s): int
    {
        $due = (string) $s['ends_at'];
        $stmt = $this->pdo->prepare('SELECT * FROM renewal_requests WHERE subscription_id = ? AND due_at = ?');
        $stmt->execute([$s['id'], $due]);
        $request = $stmt->fetch();
        if ($request && $request['requested_at'] !== null) {
            return 0;
        }
        if (!$request) {
            $this->pdo->prepare("INSERT INTO renewal_requests (subscription_id, due_at, status, created_at) VALUES (?, ?, 'envoyee', ?)")
                ->execute([$s['id'], $due, $this->clock->stamp()]);
        }
        $payment = $this->renewalPayment($s);
        if ($payment === null) {
            return 0; // passerelle injoignable : nouvel essai au passage suivant
        }
        $this->pdo->prepare('UPDATE renewal_requests SET requested_at = ?, payment_id = ? WHERE subscription_id = ? AND due_at = ?')
            ->execute([$this->clock->stamp(), $payment, $s['id'], $due]);
        $en = $s['lang'] === 'en';
        $amount = Money::fcfa($this->renewalAmount($s));
        $date = Time::local($due, 'd/m/Y');
        $this->sms->send((string) $s['phone'], $en
            ? "La Depeche: your subscription renews on $date. Approve the $amount payment on your phone. Nothing is taken without your approval."
            : "La Depeche : votre abonnement arrive à échéance le $date. Validez le paiement de $amount sur votre téléphone. Rien n’est prélevé sans votre accord.");

        return 1;
    }

    /** Rappel SMS le jour de l'échéance, une fois ; nouvelle demande si la première a échoué. @param array<string, mixed> $s */
    private function remind(array $s): int
    {
        $stmt = $this->pdo->prepare('SELECT rr.*, pay.status AS payment_status FROM renewal_requests rr LEFT JOIN payments pay ON pay.id = rr.payment_id WHERE rr.subscription_id = ? AND rr.due_at = ?');
        $stmt->execute([$s['id'], $s['ends_at']]);
        $request = $stmt->fetch();
        if (!$request || $request['requested_at'] === null || $request['reminded_at'] !== null || $request['status'] !== 'envoyee') {
            return 0;
        }
        if ($request['payment_status'] === 'echoue' && ($payment = $this->renewalPayment($s)) !== null) {
            $this->pdo->prepare('UPDATE renewal_requests SET payment_id = ? WHERE id = ?')->execute([$payment, $request['id']]);
        }
        $this->pdo->prepare('UPDATE renewal_requests SET reminded_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $request['id']]);
        $en = $s['lang'] === 'en';
        $this->sms->send((string) $s['phone'], $en
            ? 'La Depeche: your subscription is due today. Approve the payment on your phone to keep reading (3 days of grace).'
            : 'La Depeche : votre abonnement arrive à échéance aujourd’hui. Validez le paiement sur votre téléphone pour continuer à lire (3 jours de grâce).');

        return 1;
    }

    /** @param array<string, mixed> $s */
    private function renewalPayment(array $s): ?int
    {
        $amount = $this->renewalAmount($s);
        $payment = $this->newPayment((int) $s['id'], 'renouvellement', $amount, (string) $s['phone'], null, 'ren');
        try {
            $this->request($payment, $amount, (string) $s['phone'], null);
        } catch (PaymentUnavailable) {
            $this->pdo->prepare("UPDATE payments SET status = 'echoue', updated_at = ? WHERE id = ?")->execute([$this->clock->stamp(), $payment]);

            return null;
        }

        return $payment;
    }

    /** Prix garanti jusqu'à la date de garantie (hausse), sinon prix en vigueur à l'échéance. @param array<string, mixed> $s */
    private function renewalAmount(array $s): int
    {
        $due = (string) $s['ends_at'];
        if ($s['price_guaranteed_until'] !== null && $due < (string) $s['price_guaranteed_until'] && (int) $s['amount'] > 0) {
            return (int) $s['amount'];
        }

        return $this->plans->price((string) $s['code'], (string) $s['period'], $due) ?? (int) $s['amount'];
    }

    /** @param array<string, mixed> $s */
    private function invoiceNotice(array $s): void
    {
        $text = sprintf(
            "L’abonnement Entreprise de %s arrive à échéance le %s.\nPréparez la facture de renouvellement ; l’accès reste ouvert 3 jours après l’échéance sans nouveau virement.\n\n%s/redaction/monetisation\n",
            (string) ($s['email'] ?? 'compte supprimé'), Time::local((string) $s['ends_at'], 'd/m/Y'), rtrim($this->appUrl, '/')
        );
        foreach ($this->users->activeWithRole(Roles::COMMERCIAL) as $commercial) {
            $this->mailer->send((string) $commercial['email'], 'Facture Entreprise à préparer', $text);
        }
        $this->pdo->prepare('UPDATE subscriptions SET invoice_notice_sent_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $s['id']]);
    }

    /** @param array<string, mixed> $payment */
    private function confirm(array $payment, GatewayTransaction $tx): bool
    {
        $now = $this->clock->stamp();
        $this->pdo->beginTransaction();
        try {
            $claim = $this->pdo->prepare("UPDATE payments SET status = 'confirme', confirmed_at = ?, operator = COALESCE(operator, ?), updated_at = ? WHERE id = ? AND status = 'en_attente'");
            $claim->execute([$now, $tx->provider !== '' ? $tx->provider : null, $now, $payment['id']]);
            if ($claim->rowCount() !== 1) {
                $this->pdo->rollBack();

                return false; // déjà traité par un autre passage
            }
            $sub = $this->pdo->query('SELECT * FROM subscriptions WHERE id = ' . (int) $payment['subscription_id'])->fetch();
            $start = $now;
            if ($payment['purpose'] === 'renouvellement' && in_array($sub['status'], ['active', 'en_grace'], true) && $now < (string) $sub['grace_until']) {
                $start = (string) $sub['ends_at']; // payé avant l'échéance ou pendant la grâce : compté depuis l'échéance
            }
            $end = Clock::parse($start)->modify($sub['period'] === 'an' ? '+1 year' : '+1 month')->format('Y-m-d H:i:s');
            $grace = Clock::parse($end)->modify('+' . self::GRACE_DAYS . ' days')->format('Y-m-d H:i:s');
            $guarantee = $sub['price_guaranteed_until'] !== null && $start < (string) $sub['price_guaranteed_until'] ? $sub['price_guaranteed_until'] : null;
            $this->pdo->prepare(
                "UPDATE subscriptions SET status = 'active', starts_at = COALESCE(starts_at, ?), ends_at = ?, grace_until = ?, amount = ?, price_guaranteed_until = ?, cancelled_at = NULL, updated_at = ? WHERE id = ?"
            )->execute([$start, $end, $grace, $payment['amount'], $guarantee, $now, $sub['id']]);
            $this->pdo->prepare('UPDATE payments SET period_start = ?, period_end = ? WHERE id = ?')->execute([$start, $end, $payment['id']]);
            $this->pdo->prepare("UPDATE renewal_requests SET status = 'payee', payment_id = ? WHERE subscription_id = ? AND (payment_id = ? OR due_at = ?)")
                ->execute([$payment['id'], $sub['id'], $payment['id'], $sub['ends_at']]);
            // Un essai en cours cède la place à l'abonnement payé
            if ($sub['reader_id'] !== null) {
                $this->pdo->prepare("UPDATE subscriptions SET status = 'echue', trial_offer_sent_at = COALESCE(trial_offer_sent_at, ?), updated_at = ? WHERE reader_id = ? AND status = 'essai'")
                    ->execute([$now, $now, $sub['reader_id']]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->receipts->send((int) $payment['id']);

        return true;
    }

    private function fail(int $paymentId): void
    {
        $now = $this->clock->stamp();
        $stmt = $this->pdo->prepare("UPDATE payments SET status = 'echoue', updated_at = ? WHERE id = ? AND status = 'en_attente'");
        $stmt->execute([$now, $paymentId]);
        if ($stmt->rowCount() === 1) {
            $this->pdo->prepare(
                "UPDATE subscriptions SET status = 'echue', updated_at = ? WHERE status = 'en_attente' AND id = (SELECT subscription_id FROM payments WHERE id = ? AND purpose = 'souscription')"
            )->execute([$now, $paymentId]);
        }
    }

    /** Paiement « en attente » à référence unique, enregistré avant tout appel à la passerelle. */
    private function newPayment(int $subscription, string $purpose, int $amount, string $phone, ?string $operator, string $prefix): int
    {
        $now = $this->clock->stamp();
        $this->pdo->prepare(
            "INSERT INTO payments (subscription_id, method, purpose, reference, operator, phone, amount, status, created_at, updated_at)
             VALUES (?, 'mobile_money', ?, ?, ?, ?, ?, 'en_attente', ?, ?)"
        )->execute([$subscription, $purpose, 'tmp-' . bin2hex(random_bytes(12)), $operator, $phone, $amount, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE payments SET reference = ? WHERE id = ?')->execute(["dds-$prefix-$subscription-$id", $id]);

        return $id;
    }

    private function request(int $payment, int $amount, string $phone, ?string $operator): void
    {
        $reference = (string) $this->pdo->query('SELECT reference FROM payments WHERE id = ' . $payment)->fetchColumn();
        $tx = $this->gateway->deposit($amount, Money::msisdn($phone), $operator, $reference, self::MESSAGE);
        $this->pdo->prepare('UPDATE payments SET gateway_id = ?, operator = COALESCE(operator, ?), updated_at = ? WHERE id = ?')
            ->execute([$tx->id, $tx->provider !== '' ? $tx->provider : null, $this->clock->stamp(), $payment]);
    }

    /** Fin de l'accès : fin de période pour un essai ou une résiliation, fin de grâce sinon. @param array<string, mixed> $s */
    private function accessEnd(array $s): string
    {
        if ($s['ends_at'] === null) {
            return '';
        }

        return in_array($s['status'], ['essai', 'resiliee'], true) ? (string) $s['ends_at'] : (string) ($s['grace_until'] ?? $s['ends_at']);
    }

    private function setStatus(int $id, string $status): void
    {
        $this->pdo->prepare('UPDATE subscriptions SET status = ?, updated_at = ? WHERE id = ?')->execute([$status, $this->clock->stamp(), $id]);
    }

    /** @return array<string, mixed>|null */
    private function payment(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM payments WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return array<string, mixed> */
    private function reader(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM readers WHERE id = ? AND status = 'actif'");
        $stmt->execute([$id]);

        return $stmt->fetch() ?: throw new SubscriptionRefused('reader_unknown');
    }

    private function memberCount(int $subscriptionId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM subscription_members WHERE subscription_id = ?');
        $stmt->execute([$subscriptionId]);

        return (int) $stmt->fetchColumn();
    }

    /** Empreinte du numéro, gardée après la suppression du compte pour que l'essai reste unique. */
    private function phoneHash(string $phone): string
    {
        return hash_hmac('sha256', 'essai|' . preg_replace('/\D/', '', $phone), $this->appKey !== '' ? $this->appKey : 'dds');
    }
}
