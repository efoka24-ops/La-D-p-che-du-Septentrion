<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

use App\Common\Clock;
use App\Common\Mail\Mailer;
use App\Common\Time;
use App\Integrations\Teeeotp\SmsSender;
use PDO;

/** Reçus de paiement (US12, scénario 4) : e-mail et SMS au titulaire, dans sa langue, une seule fois par paiement. */
final class Receipts
{
    public function __construct(private PDO $pdo, private Clock $clock, private Mailer $mailer, private SmsSender $sms, private string $appUrl)
    {
    }

    public function send(int $paymentId): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT pay.*, s.period AS sub_period, p.name_fr, p.name_en, r.email, r.phone AS reader_phone, r.lang
             FROM payments pay JOIN subscriptions s ON s.id = pay.subscription_id JOIN plans p ON p.id = s.plan_id
             JOIN readers r ON r.id = s.reader_id
             WHERE pay.id = ? AND pay.status = 'confirme' AND pay.receipt_sent_at IS NULL"
        );
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch();
        if (!$row) {
            return;
        }
        // Garde contre un double envoi si deux contrôles se croisent
        $mark = $this->pdo->prepare('UPDATE payments SET receipt_sent_at = ? WHERE id = ? AND receipt_sent_at IS NULL');
        $mark->execute([$this->clock->stamp(), $paymentId]);
        if ($mark->rowCount() !== 1) {
            return;
        }
        $en = $row['lang'] === 'en';
        $amount = Money::fcfa((int) $row['amount']);
        $plan = $en ? $row['name_en'] : $row['name_fr'];
        $until = Time::local((string) $row['period_end'], 'd/m/Y');
        $sms = $en
            ? "La Depeche: payment of $amount received for the $plan plan. Access until $until. Receipt no. {$row['id']}."
            : "La Depeche : paiement de $amount reçu pour la formule $plan. Accès jusqu’au $until. Reçu n° {$row['id']}.";
        $url = rtrim($this->appUrl, '/') . ($en ? '/en/account/subscription/receipts/' : '/compte/abonnement/recus/') . $row['id'];
        $body = $en
            ? "Thank you for your subscription to La Dépêche du Septentrion.\n\nReceipt no. {$row['id']}\nPlan: $plan\nAmount: $amount\nPeriod: " . Time::local((string) $row['period_start'], 'd/m/Y') . " to $until\nReference: {$row['reference']}\n\nYour receipt: $url\n"
            : "Merci pour votre abonnement à La Dépêche du Septentrion.\n\nReçu n° {$row['id']}\nFormule : $plan\nMontant : $amount\nPériode : du " . Time::local((string) $row['period_start'], 'd/m/Y') . " au $until\nRéférence : {$row['reference']}\n\nVotre reçu : $url\n";
        $this->mailer->send((string) $row['email'], $en ? 'Your subscription receipt' : 'Reçu de votre abonnement', $body);
        $phone = (string) ($row['reader_phone'] ?? '');
        if ($phone !== '') {
            $this->sms->send($phone, $sms);
        }
    }
}
