<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\Support\AppTestCase;
use Tests\Support\Subscribers;

/**
 * T086 (US12, FR-018) : demande de paiement à J-3 (aucun prélèvement), rappel SMS à J0, 3 jours de grâce,
 * paiement pendant la grâce compté depuis l'échéance, après la grâce depuis le jour du paiement.
 */
final class RenewalTest extends AppTestCase
{
    use Subscribers;

    private int $reader;
    private int $subscription;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubscribers();
        $this->reader = $this->makeReader('awa@exemple.cm', '+237690000101');
        $this->subscription = $this->paidSubscription($this->reader, 'essentiel'); // du 15 janvier au 15 février 2027, 8 h UTC
        $this->sms->sent = [];
    }

    public function testPaymentRequestAtDayMinusThreeOnlyOnce(): void
    {
        $this->clock->freeze('2027-02-12 07:59:00');
        $this->subscriptions()->runRenewals();
        self::assertCount(1, $this->gateway->deposits, 'rien avant J-3');

        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        $this->subscriptions()->runRenewals();
        self::assertCount(2, $this->gateway->deposits, 'une seule demande pour l’échéance');
        self::assertSame('237690000101', $this->gateway->deposits[1]['phone'], 'à valider sur le téléphone de l’abonné');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM renewal_requests')->fetchColumn());
        self::assertSame('2027-02-15 08:00:00', $this->pdo->query('SELECT due_at FROM renewal_requests')->fetchColumn());
        self::assertCount(1, $this->sms->to('+237690000101'), 'le lecteur est prévenu de la demande');
    }

    public function testReminderSmsOnTheDueDay(): void
    {
        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        $this->sms->sent = [];

        $this->clock->freeze('2027-02-14 22:00:00'); // 23 h au Cameroun, la veille
        $this->subscriptions()->runRenewals();
        self::assertCount(0, $this->sms->sent);

        $this->clock->freeze('2027-02-14 23:30:00'); // 0 h 30 au Cameroun, le jour de l'échéance
        $this->subscriptions()->runRenewals();
        $this->subscriptions()->runRenewals();
        self::assertCount(1, $this->sms->to('+237690000101'), 'un rappel à J0');
        self::assertNotNull($this->pdo->query('SELECT reminded_at FROM renewal_requests')->fetchColumn());
    }

    public function testPaymentDuringGraceCountsFromTheDueDate(): void
    {
        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        $payment = (int) $this->pdo->query('SELECT payment_id FROM renewal_requests')->fetchColumn();

        $this->clock->freeze('2027-02-16 10:00:00');
        $this->subscriptions()->runRenewals();
        self::assertSame('en_grace', $this->subscriptionStatus());
        self::assertNotNull($this->subscriptions()->access($this->reader), 'accès gardé pendant les 3 jours de grâce');

        $this->gateway->complete($this->gateway->lastId());
        self::assertSame('confirme', $this->subscriptions()->check($payment));
        self::assertSame('active', $this->subscriptionStatus());
        self::assertSame('2027-03-15 08:00:00', $this->subscriptions()->access($this->reader)->endsAt, 'compté depuis l’échéance');
        self::assertSame('payee', $this->pdo->query('SELECT status FROM renewal_requests')->fetchColumn());
    }

    public function testAfterGraceAccessClosesAndALatePaymentStartsFromItsDay(): void
    {
        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        $payment = (int) $this->pdo->query('SELECT payment_id FROM renewal_requests')->fetchColumn();

        $this->clock->freeze('2027-02-18 08:01:00');
        $this->subscriptions()->runRenewals();
        self::assertSame('echue', $this->subscriptionStatus());
        self::assertNull($this->subscriptions()->access($this->reader), 'accès payant fermé après la grâce');

        $this->clock->freeze('2027-02-20 09:00:00');
        $this->gateway->complete($this->gateway->lastId());
        $this->subscriptions()->check($payment);
        self::assertSame('active', $this->subscriptionStatus());
        self::assertSame('2027-03-20 09:00:00', $this->subscriptions()->access($this->reader)->endsAt, 'nouvelle période à compter du paiement');
    }

    public function testEnterpriseGetsNoMobileMoneyRequest(): void
    {
        $this->pdo->exec("UPDATE subscriptions SET plan_id = (SELECT id FROM plans WHERE code = 'entreprise'), max_accounts = 5 WHERE id = {$this->subscription}");
        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertCount(1, $this->gateway->deposits, 'pas de demande Mobile Money pour l’Entreprise');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM renewal_requests')->fetchColumn());
    }

    public function testUnreachableGatewayRetriesLater(): void
    {
        $this->gateway->down = true;
        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM renewal_requests WHERE requested_at IS NOT NULL')->fetchColumn());

        $this->gateway->down = false;
        $this->clock->freeze('2027-02-12 09:00:00');
        $this->subscriptions()->runRenewals();
        self::assertCount(2, $this->gateway->deposits, 'demande envoyée au passage suivant');
    }

    private function subscriptionStatus(): string
    {
        return (string) $this->pdo->query("SELECT status FROM subscriptions WHERE id = {$this->subscription}")->fetchColumn();
    }
}
