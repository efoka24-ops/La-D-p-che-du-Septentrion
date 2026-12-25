<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Readers\Subscriptions\BankTransfers;
use App\Readers\Subscriptions\SubscriptionRefused;
use Tests\Support\AppTestCase;
use Tests\Support\Subscribers;

/**
 * T087 (US12, FR-012, SC-006) : virement Entreprise enregistré par le commercial seul, justificatif obligatoire,
 * abonnement ouvert dans la même transaction, audit, annulation motivée sans modification, prévenance à J-30.
 */
final class BankTransferTest extends AppTestCase
{
    use Subscribers;

    private string $dir;
    private int $commercial;
    private int $holder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubscribers();
        $this->dir = sys_get_temp_dir() . '/dds-justificatifs-' . bin2hex(random_bytes(4));
        $this->configure(['SUBSCRIPTION_PROOF_DIR' => $this->dir]);
        $this->commercial = $this->makeUser(['commercial'], 'commercial@exemple.cm');
        $this->holder = $this->makeReader('dg@societe.cm', '+237690000201');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function testCommercialRecordsTransferWithProofAndOpensTheSubscription(): void
    {
        $id = $this->transfers()->record($this->user($this->commercial), $this->input(), $this->pdf(), 'virement.pdf');

        $payment = $this->pdo->query("SELECT * FROM payments WHERE id = $id")->fetch();
        self::assertSame('virement', $payment['method']);
        self::assertSame('confirme', $payment['status']);
        self::assertSame('VIR-2027-001', $payment['bank_reference']);
        self::assertSame(600000, (int) $payment['amount']);
        self::assertSame($this->commercial, (int) $payment['recorded_by']);
        self::assertFileExists($this->dir . '/' . $payment['proof_path'], 'justificatif gardé hors de la racine web');
        self::assertStringNotContainsString('public', $payment['proof_path']);

        $access = $this->subscriptions()->access($this->holder);
        self::assertSame('entreprise', $access->plan);
        self::assertTrue($access->pdf);
        self::assertTrue($access->adFree);
        self::assertSame('2027-12-31 22:59:59', $access->endsAt, 'fin de la période, 23 h 59 au Cameroun');

        $audit = $this->audit('virement.enregistre');
        self::assertCount(1, $audit);
        self::assertSame('abonnement', $audit[0]['domain']);
        self::assertStringNotContainsString('VIR-2027-001', (string) $audit[0]['fields'], 'noms de champs seulement');
        self::assertContains('dg@societe.cm', $this->mailer->recipients(), 'reçu au client');
    }

    public function testOnlyTheCommercialRecordsAndTheProofIsMandatory(): void
    {
        $dp = $this->makeUser(['directeur_publication'], 'dp@exemple.cm');
        $admin = $this->makeUser(['administrateur'], 'admin@exemple.cm');
        foreach ([$dp, $admin] as $user) {
            $this->expectRefusal('forbidden', fn () => $this->transfers()->record($this->user($user), $this->input(), $this->pdf(), 'virement.pdf'));
        }
        $this->expectRefusal('proof_required', fn () => $this->transfers()->record($this->user($this->commercial), $this->input(), '', ''));
        $text = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($text, 'pas un justificatif');
        $this->expectRefusal('proof_type', fn () => $this->transfers()->record($this->user($this->commercial), $this->input(), $text, 'notes.txt'));
        $big = tempnam(sys_get_temp_dir(), 'big');
        file_put_contents($big, "%PDF-1.4\n" . str_repeat('x', 5 * 1024 * 1024));
        $this->expectRefusal('proof_size', fn () => $this->transfers()->record($this->user($this->commercial), $this->input(), $big, 'gros.pdf'));
        $this->expectRefusal('reader_unknown', fn () => $this->transfers()->record($this->user($this->commercial), ['email' => 'inconnu@societe.cm'] + $this->input(), $this->pdf(), 'virement.pdf'));
        @unlink($text);
        @unlink($big);

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM payments')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn(), 'rien d’ouvert à moitié');
        self::assertNull($this->subscriptions()->access($this->holder));
    }

    public function testAccountsAreLimitedByTheContract(): void
    {
        $this->transfers()->record($this->user($this->commercial), ['accounts' => '2'] + $this->input(), $this->pdf(), 'virement.pdf');
        $this->makeReader('rh@societe.cm', '+237690000202');
        $this->makeReader('compta@societe.cm', '+237690000203');
        $this->subscriptions()->addMember($this->holder, 'rh@societe.cm');
        $this->expectRefusal('member_limit', fn () => $this->subscriptions()->addMember($this->holder, 'compta@societe.cm'));
    }

    public function testTransferCannotBeChangedOnlyCancelledWithAReason(): void
    {
        $id = $this->transfers()->record($this->user($this->commercial), $this->input(), $this->pdf(), 'virement.pdf');
        self::assertFalse(method_exists(BankTransfers::class, 'update'), 'aucune modification possible');

        $this->expectRefusal('reason_required', fn () => $this->transfers()->cancel($this->user($this->commercial), $id, ' '));
        $this->transfers()->cancel($this->user($this->commercial), $id, 'Virement rejeté par la banque');

        $payment = $this->pdo->query("SELECT * FROM payments WHERE id = $id")->fetch();
        self::assertSame('annule', $payment['status']);
        self::assertSame('Virement rejeté par la banque', $payment['cancel_reason']);
        self::assertSame('VIR-2027-001', $payment['bank_reference'], 'la ligne reste, rien n’est effacé');
        self::assertNull($this->subscriptions()->access($this->holder), 'plus d’accès sans paiement (SC-006)');
        self::assertCount(1, $this->audit('virement.annule'));
        $this->expectRefusal('already_cancelled', fn () => $this->transfers()->cancel($this->user($this->commercial), $id, 'Deuxième annulation'));
    }

    public function testCommercialIsWarnedThirtyDaysBeforeAndGraceApplies(): void
    {
        $this->transfers()->record($this->user($this->commercial), ['starts_on' => '2027-01-15', 'ends_on' => '2027-03-14'] + $this->input(), $this->pdf(), 'virement.pdf');
        $this->mailer->messages = [];

        $this->clock->freeze('2027-02-12 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertSame([], $this->mailer->messages, 'pas encore J-30');
        $this->clock->freeze('2027-02-13 08:00:00');
        $this->subscriptions()->runRenewals();
        $this->subscriptions()->runRenewals();
        self::assertSame(['commercial@exemple.cm'], $this->mailer->recipients(), 'commercial prévenu pour la facture');
        self::assertCount(1, $this->mailer->messages);
        self::assertCount(0, $this->gateway->deposits, 'aucune demande Mobile Money');

        $this->clock->freeze('2027-03-16 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertNotNull($this->subscriptions()->access($this->holder), 'grâce de 3 jours sans virement');
        $this->clock->freeze('2027-03-18 08:00:00');
        $this->subscriptions()->runRenewals();
        self::assertNull($this->subscriptions()->access($this->holder));
    }

    public function testBackOfficeScreensAndProofDownload(): void
    {
        $id = $this->transfers()->record($this->user($this->commercial), $this->input(), $this->pdf(), 'virement.pdf');

        $this->loginAs($this->commercial);
        $page = $this->body($this->get('/redaction/monetisation'));
        self::assertStringContainsString('VIR-2027-001', $page, 'derniers paiements');
        self::assertStringContainsString('Enregistrer un virement', $page);
        $proof = $this->get("/redaction/monetisation/virements/$id/justificatif");
        self::assertSame(200, $proof->getStatusCode());
        self::assertSame('application/pdf', $proof->getHeaderLine('Content-Type'));
        self::assertStringContainsString('no-store', $proof->getHeaderLine('Cache-Control'));

        $csv = $this->get('/redaction/monetisation/paiements.csv');
        self::assertStringContainsString('text/csv', $csv->getHeaderLine('Content-Type'));
        self::assertStringContainsString('VIR-2027-001', $this->body($csv));

        $response = $this->submit("/redaction/monetisation/virements/$id/annuler", ['reason' => 'Erreur de saisie du montant']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('annule', $this->pdo->query("SELECT status FROM payments WHERE id = $id")->fetchColumn());

        $journaliste = $this->makeUser(['journaliste'], 'j@exemple.cm');
        $this->loginAs($journaliste);
        self::assertSame(403, $this->get("/redaction/monetisation/virements/$id/justificatif")->getStatusCode());
        $dp = $this->makeUser(['directeur_publication'], 'dp@exemple.cm');
        $this->loginAs($dp);
        self::assertSame(403, $this->submit('/redaction/monetisation/virements', $this->input())->getStatusCode(), 'le DP consulte, il n’enregistre pas');
    }

    /** @return array<string, string> */
    private function input(): array
    {
        return ['email' => 'dg@societe.cm', 'bank_reference' => 'VIR-2027-001', 'amount' => '600000', 'starts_on' => '2027-01-15', 'ends_on' => '2027-12-31', 'accounts' => '10'];
    }

    private function pdf(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n");

        return $path;
    }

    private function transfers(): BankTransfers
    {
        return $this->service(BankTransfers::class);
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
