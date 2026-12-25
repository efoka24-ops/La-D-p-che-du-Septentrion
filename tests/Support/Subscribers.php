<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Integrations\Payments\PaymentGateway;
use App\Integrations\Teeeotp\SmsSender;
use App\Readers\Subscriptions\Subscriptions;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/** Lecteurs vérifiés, passerelle et SMS simulés, articles payants à plusieurs paragraphes (US12). */
trait Subscribers
{
    protected FakeGateway $gateway;
    protected FakeSms $sms;

    protected function setUpSubscribers(bool $v2 = true): void
    {
        $this->gateway = new FakeGateway();
        $this->sms = new FakeSms();
        $this->overrides[PaymentGateway::class] = $this->gateway;
        $this->overrides[SmsSender::class] = $this->sms;
        $this->configure(['FEATURES_V2' => $v2 ? 'true' : 'false', 'APISUNGKU_WEBHOOK_SECRET' => FakeGateway::SECRET]);
    }

    /** Lecteur dont l'e-mail et le numéro sont vérifiés. */
    protected function makeReader(string $email, string $phone = '+237690000101', string $lang = 'fr'): int
    {
        $now = $this->clock->stamp();
        $this->pdo->prepare(
            'INSERT INTO readers (email, phone, name, password_hash, lang, email_verified_at, phone_verified_at, consent_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$email, $phone, 'Lecteur ' . $email, $this->passwords->hash(self::PASSWORD), $lang, $now, $now, $now, $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    protected function loginReader(int $id): void
    {
        $this->session->set('reader_id', $id);
    }

    protected function subscriptions(): Subscriptions
    {
        return $this->service(Subscriptions::class);
    }

    /** Paie et confirme un abonnement comme le ferait la passerelle. */
    protected function paidSubscription(int $readerId, string $plan = 'essentiel', string $period = 'mois'): int
    {
        $this->setPrice($plan, 3000);
        $payment = $this->subscriptions()->subscribe($readerId, $plan, $period);
        $this->gateway->complete($this->gateway->lastId());
        $this->subscriptions()->check($payment);

        return (int) $this->pdo->query("SELECT subscription_id FROM payments WHERE id = $payment")->fetchColumn();
    }

    /** Prix validé directement en base, en vigueur depuis le 1er janvier 2027. */
    protected function setPrice(string $plan, int $monthly, string $effective = '2027-01-01'): void
    {
        $exists = $this->pdo->prepare("SELECT COUNT(*) FROM plan_prices p JOIN plans pl ON pl.id = p.plan_id WHERE pl.code = ? AND p.status = 'valide'");
        $exists->execute([$plan]);
        if ((int) $exists->fetchColumn() > 0) {
            return;
        }
        $user = $this->makeUser(['commercial'], 'prix-' . $plan . '@exemple.cm');
        $this->pdo->prepare(
            "INSERT INTO plan_prices (plan_id, period, amount, effective_on, status, proposed_by, proposed_at, decided_by, decided_at)
             SELECT id, 'mois', ?, ?, 'valide', ?, ?, ?, ? FROM plans WHERE code = ?"
        )->execute([$monthly, $effective, $user, '2026-12-01 00:00:00', $user, '2026-12-01 00:00:00', $plan]);
    }

    /** Requête au corps brut (notifications de la passerelle). @param array<string, string> $headers */
    protected function raw(string $method, string $path, string $body, array $headers): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'https://www.exemple.test' . $path, ['REMOTE_ADDR' => '197.159.0.10'])
            ->withBody((new StreamFactory())->createStream($body));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app()->handle($request);
    }

    /** Article payant publié, avec 6 paragraphes numérotés. */
    protected function paidArticle(int $section, string $title = 'Coton : la filière se réorganise'): int
    {
        $id = $this->publishedIn($section, $title, 'Cotton: the sector reorganises');
        $blocks = ['blocks' => array_map(fn ($n) => ['id' => "p$n", 'type' => 'paragraph', 'data' => ['text' => "Paragraphe numéro $n."]], range(1, 6))];
        $this->pdo->prepare('UPDATE article_translations SET blocks = ? WHERE article_id = ?')->execute([json_encode($blocks), $id]);
        $this->pdo->prepare('UPDATE articles SET paid = 1 WHERE id = ?')->execute([$id]);

        return $id;
    }
}
