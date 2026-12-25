<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions\Http;

use App\Ads\AdPolicy;
use App\Common\Http\Session;
use App\Integrations\Payments\PaymentGateway;
use App\Integrations\Pdf\DailyEdition;
use App\Newsroom\Articles\Status;
use App\Public\Listings;
use App\Readers\Accounts\Http\AccountController;
use App\Readers\Accounts\ReaderUrls;
use App\Readers\Subscriptions\Access;
use App\Readers\Subscriptions\Money;
use App\Readers\Subscriptions\Paywall;
use App\Readers\Subscriptions\Plans;
use App\Readers\Subscriptions\SubscriptionRefused;
use App\Readers\Subscriptions\Subscriptions;
use App\Readers\Subscriptions\SubscriptionUrls;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Pages lecteur de l'abonnement (US12, V2) : offre, souscription, suivi du paiement, suite des articles payants,
 * espace abonné, édition du jour, notification de la passerelle. Pages personnelles : no-store, non indexées.
 */
final class SubscriptionController
{
    public function __construct(
        private Twig $view,
        private PDO $pdo,
        private Session $session,
        private Listings $listings,
        private Subscriptions $subscriptions,
        private Plans $plans,
        private Paywall $paywall,
        private DailyEdition $editions,
    ) {
    }

    public function offer(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->readerId();
        $access = $reader === null ? null : $this->subscriptions->access($reader);
        $trialUsed = false;
        if ($reader !== null) {
            $stmt = $this->pdo->prepare('SELECT trial_used_at FROM readers WHERE id = ?');
            $stmt->execute([$reader]);
            $trialUsed = $stmt->fetchColumn() !== null;
        }

        return $this->render($request, $response, 'public/abonnement/offre.twig', $lang, 'offer', [
            'plans' => $this->plans->all(),
            'access' => $access,
            'signed_in' => $reader !== null,
            'trial_available' => !$trialUsed && $access === null,
            'operators' => PaymentGateway::OPERATORS,
        ]);
    }

    public function subscribe(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->readerId();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }
        $body = (array) $request->getParsedBody();
        try {
            $payment = $this->subscriptions->subscribe($reader, (string) ($body['plan'] ?? ''), (string) ($body['period'] ?? 'mois'), (string) ($body['operator'] ?? '') ?: null);
        } catch (SubscriptionRefused $e) {
            $this->session->flash($e->messageIn($lang), 'error');

            return $this->redirect($response, SubscriptionUrls::to($lang, 'offer'));
        }

        return $this->redirect($response, SubscriptionUrls::to($lang, 'payment') . '/' . $payment);
    }

    public function trial(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->readerId();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }
        try {
            $this->subscriptions->startTrial($reader);
            $this->session->flash($lang === 'en' ? 'Your 7-day trial of the Complete plan has started. Nothing will be charged.' : 'Votre essai de 7 jours de la formule Intégral commence. Rien ne sera prélevé.', 'success');

            return $this->redirect($response, SubscriptionUrls::to($lang, 'account'));
        } catch (SubscriptionRefused $e) {
            $this->session->flash($e->messageIn($lang), 'error');

            return $this->redirect($response, SubscriptionUrls::to($lang, 'offer'));
        }
    }

    /** @param array<string, string> $args */
    public function payment(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $reader = $this->readerId() ?? throw new HttpNotFoundException($request);
        $payment = $this->subscriptions->paymentOf($reader, (int) $args['id']) ?? throw new HttpNotFoundException($request);
        $status = $this->subscriptions->check((int) $payment['id']);

        return $this->render($request, $response, 'public/abonnement/paiement.twig', $lang, 'offer', [
            'payment' => $payment + ['amount_label' => Money::fcfa((int) $payment['amount'])],
            'status' => $status,
            'refresh' => $status === 'en_attente',
        ]);
    }

    /** Suite d'un article payant, demandée par abonnement.js ; jamais en cache. @param array<string, string> $args */
    public function rest(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $stmt = $this->pdo->prepare('SELECT a.*, t.blocks FROM articles a JOIN article_translations t ON t.article_id = a.id AND t.lang = ? WHERE a.id = ? AND a.status = ? AND a.paid = 1');
        $stmt->execute([$lang, (int) $args['id'], Status::PUBLIE]);
        $article = $stmt->fetch() ?: throw new HttpNotFoundException($request);
        $reader = $this->readerId();
        $response = $response->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex');
        if ($this->subscriptions->canRead($article, $reader)) {
            $response->getBody()->write($this->paywall->rest($article, $lang));

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        }
        $access = $reader === null ? null : $this->subscriptions->access($reader);

        return $this->view->render($response->withStatus(403), 'public/abonnement/_offre-suite.twig', [
            'lang' => $lang,
            'archive' => $access !== null,
            'urls' => SubscriptionUrls::all($lang),
            'login' => ReaderUrls::to($lang, 'login'),
            'signed_in' => $reader !== null,
        ]);
    }

    public function account(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->readerId();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }
        $held = $this->subscriptions->held($reader);

        return $this->render($request, $response, 'public/abonnement/espace.twig', $lang, 'account', [
            'access' => $this->subscriptions->access($reader),
            'held' => $held,
            'members' => $held ? $this->subscriptions->members((int) $held['id']) : [],
            'receipts' => array_map(fn ($r) => $r + ['amount_label' => Money::fcfa((int) $r['amount'])], $this->subscriptions->receipts($reader)),
        ]);
    }

    public function addMember(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->act($response, $lang, function (int $reader) use ($request, $lang) {
            $this->subscriptions->addMember($reader, (string) (((array) $request->getParsedBody())['email'] ?? ''));

            return $lang === 'en' ? 'Account added.' : 'Compte ajouté.';
        });
    }

    /** @param array<string, string> $args */
    public function removeMember(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        return $this->act($response, $lang, function (int $reader) use ($args, $lang) {
            $this->subscriptions->removeMember($reader, (int) $args['id']);

            return $lang === 'en' ? 'Account removed.' : 'Compte retiré.';
        });
    }

    public function cancel(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->act($response, $lang, function (int $reader) use ($lang) {
            $this->subscriptions->cancel($reader);

            return $lang === 'en' ? 'Subscription cancelled: you keep access until the end of the paid period.' : 'Abonnement résilié : vous gardez l’accès jusqu’à la fin de la période payée.';
        });
    }

    /** @param array<string, string> $args */
    public function receipt(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $reader = $this->readerId() ?? throw new HttpNotFoundException($request);
        $payment = $this->subscriptions->paymentOf($reader, (int) $args['id']);
        if ($payment === null || $payment['status'] !== 'confirme') {
            throw new HttpNotFoundException($request);
        }

        return $this->render($request, $response, 'public/abonnement/recu.twig', $lang, 'account', [
            'payment' => $payment + ['amount_label' => Money::fcfa((int) $payment['amount'])],
        ]);
    }

    public function edition(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->readerId();
        $access = $reader === null ? null : $this->subscriptions->access($reader);
        $row = $this->editions->latest($lang);

        return $this->render($request, $response, 'public/abonnement/edition.twig', $lang, 'edition', [
            'access' => $access,
            'edition' => $row,
            'edition_label' => $row ? $this->editions->dateLabel((string) $row['day'], $lang) : '',
            'available' => $row !== null && $this->editions->path($row) !== null,
        ]);
    }

    /** @param array<string, string> $args */
    public function editionPdf(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $reader = $this->readerId();
        $access = $reader === null ? null : $this->subscriptions->access($reader);
        if ($access === null || !$access->pdf) {
            $response->getBody()->write($lang === 'en' ? 'The daily edition is included in the Complete and Business plans.' : 'L’édition du jour est comprise dans les formules Intégral et Entreprise.');

            return $response->withStatus(403)->withHeader('Content-Type', 'text/plain; charset=utf-8')->withHeader('Cache-Control', 'no-store');
        }
        $row = $this->editions->forDay((string) $args['day'], $lang);
        $path = $row === null ? null : $this->editions->path($row);
        if ($path === null) {
            throw new HttpNotFoundException($request);
        }
        $response->getBody()->write((string) file_get_contents($path));

        return $response->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="la-depeche-' . $args['day'] . '-' . $lang . '.pdf"')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    public function webhook(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $headers = [];
        foreach (['X-Apisungku-Timestamp', 'X-Apisungku-Signature', 'X-Apisungku-Delivery', 'X-Apisungku-Event'] as $name) {
            $headers[$name] = $request->getHeaderLine($name);
        }
        $status = $this->subscriptions->notification((string) $request->getBody(), $headers);
        $response->getBody()->write($status === 200 ? '{"ok":true}' : '{"ok":false}');

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }

    /** @param callable(int): string $action */
    private function act(ResponseInterface $response, string $lang, callable $action): ResponseInterface
    {
        $reader = $this->readerId();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }
        try {
            $this->session->flash($action($reader), 'success');
        } catch (SubscriptionRefused $e) {
            $this->session->flash($e->messageIn($lang), 'error');
        }

        return $this->redirect($response, SubscriptionUrls::to($lang, 'account'));
    }

    private function readerId(): ?int
    {
        $id = $this->session->get(AccountController::SESSION_KEY);

        return is_int($id) ? $id : null;
    }

    private function redirect(ResponseInterface $response, string $to): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', $to)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Cookie « sans publicité » aligné sur la formule du lecteur connecté (US13, scénario 2).
     */
    private function adCookie(ServerRequestInterface $request, ResponseInterface $response, ?Access $access): ResponseInterface
    {
        $secure = $request->getUri()->getScheme() === 'https' ? '; Secure' : '';
        if ($access !== null && $access->adFree) {
            return $response->withAddedHeader('Set-Cookie', AdPolicy::COOKIE . '=1; Path=/; Max-Age=2592000; SameSite=Lax' . $secure);
        }
        if (isset($request->getCookieParams()[AdPolicy::COOKIE]) || str_contains($request->getHeaderLine('Cookie'), AdPolicy::COOKIE . '=')) {
            return $response->withAddedHeader('Set-Cookie', AdPolicy::COOKIE . '=; Path=/; Max-Age=0; SameSite=Lax' . $secure);
        }

        return $response;
    }

    /** @param array<string, mixed> $data */
    private function render(ServerRequestInterface $request, ResponseInterface $response, string $template, string $lang, string $page, array $data = []): ResponseInterface
    {
        $reader = $this->readerId();
        $response = $response->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow');
        if ($reader !== null) {
            $response = $this->adCookie($request, $response, $data['access'] ?? $this->subscriptions->access($reader));
        }

        return $this->view->render($response, $template, $data + [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'urls' => SubscriptionUrls::all($lang),
            'reader_urls' => ReaderUrls::all($lang),
            'alternates' => ['fr' => SubscriptionUrls::to('fr', $page), 'en' => SubscriptionUrls::to('en', $page)],
            'flash' => $this->session->takeFlash(),
            'error' => null,
            'access' => $data['access'] ?? null,
            'no_ads' => true,
        ]);
    }
}
