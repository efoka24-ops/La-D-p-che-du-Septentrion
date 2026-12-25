<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Readers\Subscriptions\Plans;
use App\Readers\Subscriptions\SubscriptionRefused;
use Tests\Support\AppTestCase;
use Tests\Support\Subscribers;

/**
 * T094 (US12, FR-024) : le commercial propose, le directeur de la publication seul valide ou refuse avec motif ;
 * prix appliqué aux nouvelles souscriptions à sa date d'effet, garanti aux abonnés en cours jusqu'à la première
 * échéance à 30 jours, préavis envoyé ; baisse appliquée dès la prochaine échéance sans préavis ; historique.
 */
final class PlanPriceTest extends AppTestCase
{
    use Subscribers;

    private int $commercial;
    private int $dp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubscribers();
        $this->commercial = $this->makeUser(['commercial'], 'commercial@exemple.cm');
        $this->dp = $this->makeUser(['directeur_publication'], 'dp@exemple.cm');
        $this->setPrice('essentiel', 3000);
    }

    public function testProposalHasNoEffectUntilTheDirectorDecides(): void
    {
        $id = $this->plans()->propose($this->user($this->commercial), 'essentiel', '4000', '2027-02-01');

        self::assertSame('en_attente', $this->priceStatus($id));
        self::assertSame(3000, $this->plans()->monthlyPrice('essentiel', '2027-03-01 00:00:00'), 'rien ne change pour les lecteurs');
        self::assertContains('dp@exemple.cm', $this->mailer->recipients(), 'le directeur de la publication est prévenu');

        $admin = $this->makeUser(['administrateur'], 'admin@exemple.cm');
        $rc = $this->makeUser(['redacteur_en_chef'], 'rc@exemple.cm');
        foreach ([$this->commercial, $admin, $rc] as $user) {
            $this->expectRefusal('forbidden', fn () => $this->plans()->decide($this->user($user), $id, true));
        }
        $this->expectRefusal('forbidden', fn () => $this->plans()->propose($this->user($this->dp), 'essentiel', '4000', '2027-02-01'));
        $this->expectRefusal('contract_price', fn () => $this->plans()->propose($this->user($this->commercial), 'entreprise', '90000', '2027-02-01'));
        $this->expectRefusal('effective_past', fn () => $this->plans()->propose($this->user($this->commercial), 'essentiel', '4000', '2027-01-14'));
        $this->expectRefusal('amount', fn () => $this->plans()->propose($this->user($this->commercial), 'essentiel', '0', '2027-02-01'));
    }

    public function testRefusalNeedsAReasonAndIsAudited(): void
    {
        $id = $this->plans()->propose($this->user($this->commercial), 'essentiel', '4000', '2027-02-01');
        $this->expectRefusal('reason_required', fn () => $this->plans()->decide($this->user($this->dp), $id, false, ''));
        $this->plans()->decide($this->user($this->dp), $id, false, 'Hausse trop forte pour le lancement');

        self::assertSame('refuse', $this->priceStatus($id));
        self::assertCount(1, $this->audit('prix.refuse'));
        self::assertSame(3000, $this->plans()->monthlyPrice('essentiel', '2027-03-01 00:00:00'));
        $this->expectRefusal('already_decided', fn () => $this->plans()->decide($this->user($this->dp), $id, true));
    }

    public function testValidatedPriceAppliesToNewSubscriptionsFromItsEffectiveDate(): void
    {
        $id = $this->plans()->propose($this->user($this->commercial), 'essentiel', '4000', '2027-02-01');
        $this->plans()->decide($this->user($this->dp), $id, true);
        self::assertCount(1, $this->audit('prix.valide'));

        self::assertSame(3000, $this->plans()->monthlyPrice('essentiel', '2027-01-31 22:00:00'));
        self::assertSame(4000, $this->plans()->monthlyPrice('essentiel', '2027-02-01 08:00:00'));
        self::assertSame(40000, $this->plans()->price('essentiel', 'an', '2027-02-01 08:00:00'), 'l’année vaut 10 mois');

        $reader = $this->makeReader('awa@exemple.cm');
        $this->clock->freeze('2027-02-02 08:00:00');
        $this->subscriptions()->subscribe($reader, 'essentiel', 'mois');
        self::assertSame(4000, (int) $this->gateway->deposits[0]['amount']);
    }

    public function testCurrentSubscriberKeepsHisPriceUntilTheFirstDueDateThirtyDaysAfterAndIsWarned(): void
    {
        $reader = $this->makeReader('awa@exemple.cm', '+237690000101');
        $this->paidSubscription($reader, 'essentiel'); // échéances : 15 février, 15 mars…
        $this->sms->sent = [];
        $this->mailer->messages = [];

        $this->clock->freeze('2027-01-20 08:00:00');
        $id = $this->plans()->propose($this->user($this->commercial), 'essentiel', '4000', '2027-02-01');
        $this->plans()->decide($this->user($this->dp), $id, true);
        self::assertSame('2027-03-15 08:00:00', $this->pdo->query('SELECT price_guaranteed_until FROM subscriptions')->fetchColumn(), '15 février < 19 février (validation + 30 jours)');

        $this->mailer->messages = [];
        self::assertSame(1, $this->plans()->sendNotices());
        self::assertSame(0, $this->plans()->sendNotices(), 'préavis envoyé une seule fois');
        self::assertContains('awa@exemple.cm', $this->mailer->recipients());
        $sms = $this->sms->to('+237690000101');
        self::assertCount(1, $sms);
        self::assertStringContainsString('4 000 FCFA', $sms[0]['message']);
        self::assertStringContainsString('15/03/2027', $sms[0]['message']);

        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertSame(3000, (int) end($this->gateway->deposits)['amount'], 'prix garanti à l’échéance du 15 février');
        $this->gateway->complete($this->gateway->lastId());
        $this->subscriptions()->check((int) $this->pdo->query('SELECT MAX(id) FROM payments')->fetchColumn());

        $this->clock->freeze('2027-03-12 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertSame(4000, (int) end($this->gateway->deposits)['amount'], 'nouveau prix à la première échéance à 30 jours');
    }

    public function testDecreaseAppliesAtTheNextDueDateWithoutNotice(): void
    {
        $reader = $this->makeReader('awa@exemple.cm', '+237690000101');
        $this->paidSubscription($reader, 'essentiel');
        $this->sms->sent = [];
        $this->mailer->messages = [];

        $this->clock->freeze('2027-01-20 08:00:00');
        $id = $this->plans()->propose($this->user($this->commercial), 'essentiel', '2500', '2027-02-01');
        $this->plans()->decide($this->user($this->dp), $id, true);
        $this->mailer->messages = [];
        self::assertSame(0, $this->plans()->sendNotices(), 'pas de préavis pour une baisse');
        self::assertCount(0, $this->sms->sent);

        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertSame(2500, (int) end($this->gateway->deposits)['amount']);
    }

    public function testHistoryAndDirectorQueueInTheBackOffice(): void
    {
        $id = $this->plans()->propose($this->user($this->commercial), 'integral', '6000', '2027-02-01');
        $history = $this->plans()->history('integral');
        self::assertSame('en_attente', $history[0]['status']);
        self::assertSame($this->pdo->query("SELECT name FROM users WHERE id = {$this->commercial}")->fetchColumn(), $history[0]['proposer_name'], 'qui a proposé');
        self::assertSame(6000, (int) $history[0]['amount']);

        $this->loginAs($this->dp);
        $page = $this->body($this->get('/redaction/monetisation'));
        self::assertStringContainsString('Prix à valider', $page);
        self::assertStringContainsString('6 000 FCFA', $page);
        $response = $this->submit("/redaction/monetisation/prix/$id/decision", ['decision' => 'valider']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('valide', $this->priceStatus($id));
        $history = $this->plans()->history('integral');
        self::assertNotNull($history[0]['decided_at']);
        self::assertNotSame('', (string) $history[0]['decider_name']);

        $this->loginAs($this->commercial);
        self::assertSame(403, $this->submit("/redaction/monetisation/prix/$id/decision", ['decision' => 'valider'])->getStatusCode());
        $response = $this->submit('/redaction/monetisation/prix', ['plan' => 'essentiel', 'amount' => '3500', 'effective_on' => '2027-03-01']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM plan_prices WHERE status = 'en_attente'")->fetchColumn());
    }

    private function plans(): Plans
    {
        return $this->service(Plans::class);
    }

    private function priceStatus(int $id): string
    {
        return (string) $this->pdo->query("SELECT status FROM plan_prices WHERE id = $id")->fetchColumn();
    }

    private function user(int $id): \App\Common\Auth\CurrentUser
    {
        return $this->service(Users::class)->current($id);
    }

    private function expectRefusal(string $code, callable $action): void
    {
        try {
            $action();
            self::fail("refus « $code » attendu");
        } catch (SubscriptionRefused $e) {
            self::assertSame($code, $e->getMessage());
        }
    }
}
