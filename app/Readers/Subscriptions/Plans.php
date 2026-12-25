<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Common\Mail\Mailer;
use App\Common\Rbac\Roles;
use App\Common\Time;
use App\Integrations\Teeeotp\SmsSender;
use DateTimeImmutable;
use PDO;

/**
 * Formules et prix (FR-024) : le commercial propose un prix au mois, le directeur de la publication seul
 * le valide ou le refuse avec motif. L'année vaut 10 mois. Un prix validé s'applique aux nouvelles
 * souscriptions à sa date d'effet ; une hausse est garantie aux abonnés en cours jusqu'à leur première
 * échéance tombant 30 jours au moins après la validation, avec préavis ; une baisse s'applique dès l'échéance suivante.
 */
final class Plans
{
    public const MONTHS_PER_YEAR = 10;
    public const NOTICE_DAYS = 30;

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private AuditLog $audit,
        private Mailer $mailer,
        private SmsSender $sms,
        private Users $users,
        private string $appUrl,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function plan(string $code): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM plans WHERE code = ? AND status = 'active'");
        $stmt->execute([$code]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Formules et prix en vigueur, pour la page d'abonnement et le back-office.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->pdo->query("SELECT * FROM plans WHERE status = 'active' ORDER BY id")->fetchAll();

        return array_map(function (array $p) {
            $month = $this->monthlyPrice((string) $p['code']);

            return $p + [
                'monthly' => $month,
                'yearly' => $month === null ? null : $month * self::MONTHS_PER_YEAR,
                'monthly_label' => $month === null ? '' : Money::fcfa($month),
                'yearly_label' => $month === null ? '' : Money::fcfa($month * self::MONTHS_PER_YEAR),
            ];
        }, $rows);
    }

    public function propose(CurrentUser $user, string $plan, string|int $amount, string $effectiveOn): int
    {
        if (!$user->can('monetisation.manage')) {
            throw new SubscriptionRefused('forbidden');
        }
        $row = $this->plan($plan) ?? throw new SubscriptionRefused('plan_unknown');
        if ($row['payment'] === 'virement') {
            throw new SubscriptionRefused('contract_price');
        }
        $amount = trim((string) $amount);
        if (!ctype_digit($amount) || (int) $amount <= 0 || (int) $amount > 10_000_000) {
            throw new SubscriptionRefused('amount');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveOn);
        if ($date === false || $date->format('Y-m-d') !== $effectiveOn) {
            throw new SubscriptionRefused('effective_past');
        }
        if ($effectiveOn < Time::local($this->clock->stamp(), 'Y-m-d')) {
            throw new SubscriptionRefused('effective_past');
        }
        $this->pdo->prepare(
            "INSERT INTO plan_prices (plan_id, period, amount, effective_on, status, proposed_by, proposed_at) VALUES (?, 'mois', ?, ?, 'en_attente', ?, ?)"
        )->execute([$row['id'], (int) $amount, $effectiveOn, $user->id, $this->clock->stamp()]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::ABONNEMENT, 'prix.propose', 'plan_price', $id, ['amount', 'effective_on']);

        $text = sprintf(
            "%s propose un prix pour la formule %s : %s par mois (%s par an), à partir du %s.\n\nÀ valider ou refuser : %s/redaction/monetisation\n",
            $user->name, $row['name_fr'], Money::fcfa((int) $amount), Money::fcfa((int) $amount * self::MONTHS_PER_YEAR),
            $date->format('d/m/Y'), rtrim($this->appUrl, '/')
        );
        foreach ($this->users->activeWithRole(Roles::DP) as $dp) {
            $this->mailer->send((string) $dp['email'], 'Prix à valider : formule ' . $row['name_fr'], $text);
        }

        return $id;
    }

    public function decide(CurrentUser $user, int $id, bool $approve, string $reason = ''): void
    {
        if (!$user->can('prices.validate')) {
            throw new SubscriptionRefused('forbidden');
        }
        $stmt = $this->pdo->prepare('SELECT pp.*, p.code, p.name_fr FROM plan_prices pp JOIN plans p ON p.id = pp.plan_id WHERE pp.id = ?');
        $stmt->execute([$id]);
        $price = $stmt->fetch() ?: throw new SubscriptionRefused('price_unknown');
        if ($price['status'] !== 'en_attente') {
            throw new SubscriptionRefused('already_decided');
        }
        $now = $this->clock->stamp();
        if (!$approve) {
            $reason = trim($reason);
            if ($reason === '') {
                throw new SubscriptionRefused('reason_required');
            }
            $this->pdo->prepare("UPDATE plan_prices SET status = 'refuse', decided_by = ?, decided_at = ?, refusal_reason = ? WHERE id = ?")
                ->execute([$user->id, $now, mb_substr($reason, 0, 500), $id]);
            $this->audit->record($user->id, AuditLog::ABONNEMENT, 'prix.refuse', 'plan_price', $id, ['status', 'refusal_reason']);
            $this->tellProposer($price, "Le directeur de la publication a refusé le prix proposé pour la formule {$price['name_fr']} : $reason");

            return;
        }

        // Prix en vigueur à la date d'effet avant cette décision : une hausse ouvre la garantie et le préavis
        $before = $this->monthlyPriceOn((string) $price['code'], (string) $price['effective_on']);
        $increase = $before !== null && (int) $price['amount'] > $before;
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("UPDATE plan_prices SET status = 'valide', decided_by = ?, decided_at = ?, notice_sent_at = ? WHERE id = ?")
                ->execute([$user->id, $now, $increase ? null : $now, $id]);
            if ($increase) {
                $this->guarantee((int) $price['plan_id'], (string) $price['effective_on']);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->audit->record($user->id, AuditLog::ABONNEMENT, 'prix.valide', 'plan_price', $id, ['status']);
        $this->tellProposer($price, "Le directeur de la publication a validé le prix proposé pour la formule {$price['name_fr']}.");
    }

    /** Prix au mois en vigueur à un instant (UTC), d'après le jour au Cameroun. */
    public function monthlyPrice(string $plan, ?string $at = null): ?int
    {
        return $this->monthlyPriceOn($plan, Time::local($at ?? $this->clock->stamp(), 'Y-m-d'));
    }

    public function price(string $plan, string $period, ?string $at = null): ?int
    {
        $month = $this->monthlyPrice($plan, $at);

        return $month === null ? null : $month * ($period === 'an' ? self::MONTHS_PER_YEAR : 1);
    }

    /** @return list<array<string, mixed>> */
    public function history(string $plan): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT pp.*, p.code AS plan, p.name_fr AS plan_name, up.name AS proposer_name, ud.name AS decider_name
             FROM plan_prices pp JOIN plans p ON p.id = pp.plan_id
             JOIN users up ON up.id = pp.proposed_by LEFT JOIN users ud ON ud.id = pp.decided_by
             WHERE p.code = ? ORDER BY pp.id DESC'
        );
        $stmt->execute([$plan]);

        return array_map(fn ($r) => $r + ['amount_label' => Money::fcfa((int) $r['amount'])], $stmt->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public function pending(): array
    {
        $rows = $this->pdo->query(
            "SELECT pp.*, p.code AS plan, p.name_fr AS plan_name, u.name AS proposer_name
             FROM plan_prices pp JOIN plans p ON p.id = pp.plan_id JOIN users u ON u.id = pp.proposed_by
             WHERE pp.status = 'en_attente' ORDER BY pp.proposed_at"
        )->fetchAll();

        return array_map(fn ($r) => $r + [
            'amount_label' => Money::fcfa((int) $r['amount']),
            'current_label' => ($cur = $this->monthlyPrice((string) $r['plan'])) === null ? '—' : Money::fcfa($cur),
        ], $rows);
    }

    /**
     * Préavis des hausses validées (cron) : e-mail et SMS aux abonnés en cours, une seule fois.
     *
     * @return int nombre d'abonnés prévenus
     */
    public function sendNotices(): int
    {
        $prices = $this->pdo->query(
            "SELECT pp.*, p.code, p.name_fr, p.name_en FROM plan_prices pp JOIN plans p ON p.id = pp.plan_id
             WHERE pp.status = 'valide' AND pp.notice_sent_at IS NULL ORDER BY pp.decided_at DESC, pp.id DESC"
        )->fetchAll();
        $sent = 0;
        $done = [];
        foreach ($prices as $price) {
            // Un seul préavis par formule : celui du dernier prix validé (les plus anciens sont seulement marqués)
            if (isset($done[$price['plan_id']])) {
                $this->pdo->prepare('UPDATE plan_prices SET notice_sent_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $price['id']]);
                continue;
            }
            $done[$price['plan_id']] = true;
            $subs = $this->pdo->prepare(
                "SELECT s.*, r.email, r.phone, r.lang FROM subscriptions s JOIN readers r ON r.id = s.reader_id
                 WHERE s.plan_id = ? AND s.trial = 0 AND s.status IN ('active', 'en_grace') AND s.price_guaranteed_until IS NOT NULL"
            );
            $subs->execute([$price['plan_id']]);
            foreach ($subs->fetchAll() as $sub) {
                $en = $sub['lang'] === 'en';
                $amount = Money::fcfa((int) $price['amount'] * ($sub['period'] === 'an' ? self::MONTHS_PER_YEAR : 1));
                $from = Time::local((string) $sub['price_guaranteed_until'], 'd/m/Y');
                $name = $en ? $price['name_en'] : $price['name_fr'];
                $text = $en
                    ? sprintf('La Depeche: your %s plan will cost %s per %s from %s. Cancel anytime in your account.', $name, $amount, $sub['period'] === 'an' ? 'year' : 'month', $from)
                    : sprintf('La Depeche : votre formule %s passera à %s par %s à partir du %s. Résiliable à tout moment depuis votre compte.', $name, $amount, $sub['period'] === 'an' ? 'an' : 'mois', $from);
                $this->mailer->send((string) $sub['email'], $en ? 'Change in your subscription price' : 'Évolution du prix de votre abonnement', $text . "\n\n" . rtrim($this->appUrl, '/') . ($en ? '/en/account/subscription' : '/compte/abonnement') . "\n");
                $this->sms->send((string) $sub['phone'], $text);
                $sent++;
            }
            $this->pdo->prepare('UPDATE plan_prices SET notice_sent_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $price['id']]);
        }

        return $sent;
    }

    private function monthlyPriceOn(string $plan, string $day): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT pp.amount FROM plan_prices pp JOIN plans p ON p.id = pp.plan_id
             WHERE p.code = ? AND pp.status = 'valide' AND pp.effective_on <= ? ORDER BY pp.effective_on DESC, pp.decided_at DESC, pp.id DESC LIMIT 1"
        );
        $stmt->execute([$plan, $day]);
        $amount = $stmt->fetchColumn();

        return $amount === false ? null : (int) $amount;
    }

    /** Hausse : ancien prix garanti jusqu'à la première échéance à 30 jours au moins de la validation (et pas avant la date d'effet). */
    private function guarantee(int $planId, string $effectiveOn): void
    {
        $threshold = max($this->clock->now()->modify('+' . self::NOTICE_DAYS . ' days')->format('Y-m-d H:i:s'), (string) Time::toUtc($effectiveOn . ' 00:00:00'));
        $stmt = $this->pdo->prepare("SELECT id, ends_at, period FROM subscriptions WHERE plan_id = ? AND trial = 0 AND status IN ('active', 'en_grace') AND ends_at IS NOT NULL");
        $stmt->execute([$planId]);
        $update = $this->pdo->prepare('UPDATE subscriptions SET price_guaranteed_until = ?, updated_at = ? WHERE id = ?');
        foreach ($stmt->fetchAll() as $sub) {
            $due = Clock::parse((string) $sub['ends_at']);
            $step = $sub['period'] === 'an' ? '+1 year' : '+1 month';
            while ($due->format('Y-m-d H:i:s') < $threshold) {
                $due = $due->modify($step);
            }
            $update->execute([$due->format('Y-m-d H:i:s'), $this->clock->stamp(), $sub['id']]);
        }
    }

    /** @param array<string, mixed> $price */
    private function tellProposer(array $price, string $text): void
    {
        $stmt = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
        $stmt->execute([$price['proposed_by']]);
        $email = $stmt->fetchColumn();
        if ($email) {
            $this->mailer->send((string) $email, 'Proposition de prix : formule ' . $price['name_fr'], $text . "\n");
        }
    }
}
