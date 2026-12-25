<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Cache\CacheInvalidator;
use App\Common\Http\Session;
use App\Common\Time;
use App\Readers\Subscriptions\BankTransfers;
use App\Readers\Subscriptions\Money;
use App\Readers\Subscriptions\Paywall;
use App\Readers\Subscriptions\Plans;
use App\Readers\Subscriptions\SubscriptionRefused;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * Back-office des abonnements (US12) : propositions de prix du commercial, décision du directeur de la publication,
 * réglage du paywall, virements Entreprise, export des paiements. Données de l'écran « Abonnements & publicité ».
 */
final class BackOfficeController
{
    public function __construct(
        private PDO $pdo,
        private Session $session,
        private Plans $plans,
        private BankTransfers $transfers,
        private Paywall $paywall,
        private ?CacheInvalidator $cache = null,
    ) {
    }

    /** Données ajoutées à redaction/monetisation.twig. @return array<string, mixed> */
    public function board(CurrentUser $user): array
    {
        $plans = $this->plans->all();

        return [
            'plans' => $plans,
            'pending' => $this->plans->pending(),
            'history' => array_merge(...array_map(fn ($p) => array_slice($this->plans->history((string) $p['code']), 0, 5), $plans)),
            'free_blocks' => $this->paywall->freeBlocks(),
            'payments' => $this->payments(30),
            'renewals' => $this->renewals(),
            'can_manage' => $user->can('monetisation.manage'),
            'can_validate' => $user->can('prices.validate'),
            'today' => Time::local(gmdate('Y-m-d H:i:s'), 'Y-m-d'),
        ];
    }

    public function propose(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();

        return $this->attempt($request, $response, function () use ($request, $body) {
            $this->plans->propose($this->user($request), (string) ($body['plan'] ?? ''), (string) ($body['amount'] ?? ''), (string) ($body['effective_on'] ?? ''));

            return 'Proposition envoyée au directeur de la publication.';
        });
    }

    /** @param array<string, string> $args */
    public function decide(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $approve = ($body['decision'] ?? '') === 'valider';

        return $this->attempt($request, $response, function () use ($request, $args, $approve, $body) {
            $this->plans->decide($this->user($request), (int) $args['id'], $approve, (string) ($body['reason'] ?? ''));

            return $approve ? 'Prix validé.' : 'Prix refusé.';
        });
    }

    public function settings(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, function () use ($request) {
            $this->paywall->setFreeBlocks($this->user($request), (string) (((array) $request->getParsedBody())['free_blocks'] ?? ''));
            $this->cache?->all(); // les pages payantes en cache portent l'ancien nombre de paragraphes

            return 'Réglage enregistré.';
        });
    }

    public function recordTransfer(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $file = $request->getUploadedFiles()['justificatif'] ?? null;
        $path = '';
        $name = '';
        if ($file instanceof UploadedFileInterface && $file->getError() === UPLOAD_ERR_OK) {
            $path = (string) $file->getStream()->getMetadata('uri');
            $name = (string) $file->getClientFilename();
        } elseif ($file instanceof UploadedFileInterface && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $this->session->flash((new SubscriptionRefused('proof_size'))->messageIn('fr'), 'error');

            return $this->back($response);
        }

        return $this->attempt($request, $response, function () use ($request, $path, $name) {
            $id = $this->transfers->record($this->user($request), (array) $request->getParsedBody(), $path, $name);

            return "Virement enregistré (paiement n° $id) : l’abonnement est ouvert et le reçu envoyé.";
        });
    }

    /** @param array<string, string> $args */
    public function cancelTransfer(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function () use ($request, $args) {
            $this->transfers->cancel($this->user($request), (int) $args['id'], (string) (((array) $request->getParsedBody())['reason'] ?? ''));

            return 'Virement annulé : l’accès correspondant est fermé.';
        });
    }

    /** @param array<string, string> $args */
    public function proof(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $proof = $this->transfers->proof((int) $args['id']) ?? throw new HttpNotFoundException($request);
        $response->getBody()->write((string) file_get_contents($proof['path']));

        return $response->withHeader('Content-Type', $proof['type'])
            ->withHeader('Content-Disposition', 'inline; filename="justificatif-' . (int) $args['id'] . '"')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function export(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['id', 'date', 'formule', 'moyen', 'objet', 'montant_fcfa', 'statut', 'reference', 'reference_virement', 'operateur', 'debut', 'fin'], ';');
        foreach ($this->payments(5000) as $p) {
            fputcsv($out, [
                $p['id'], $p['created_local'], $p['plan_name'], $p['method'], $p['purpose'], $p['amount'], $p['status'], $p['reference'],
                (string) $p['bank_reference'], (string) $p['operator'], Time::local($p['period_start'], 'd/m/Y'), Time::local($p['period_end'], 'd/m/Y'),
            ], ';');
        }
        rewind($out);
        $response->getBody()->write("\xEF\xBB\xBF" . stream_get_contents($out));
        fclose($out);

        return $response->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="paiements.csv"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** Derniers paiements, sans numéro de téléphone (donnée personnelle inutile ici). @return list<array<string, mixed>> */
    private function payments(int $limit): array
    {
        $rows = $this->pdo->query(
            'SELECT pay.id, pay.method, pay.purpose, pay.reference, pay.bank_reference, pay.operator, pay.amount, pay.status, pay.period_start, pay.period_end,
                    pay.created_at, pay.proof_path, pay.cancel_reason, p.name_fr AS plan_name, r.email
             FROM payments pay JOIN subscriptions s ON s.id = pay.subscription_id JOIN plans p ON p.id = s.plan_id LEFT JOIN readers r ON r.id = s.reader_id
             ORDER BY pay.id DESC LIMIT ' . max(1, $limit)
        )->fetchAll();

        return array_map(fn ($r) => $r + ['amount_label' => Money::fcfa((int) $r['amount']), 'created_local' => Time::local((string) $r['created_at'])], $rows);
    }

    /** Renouvellements en attente de paiement. @return list<array<string, mixed>> */
    private function renewals(): array
    {
        $rows = $this->pdo->query(
            "SELECT rr.due_at, rr.requested_at, rr.reminded_at, p.name_fr AS plan_name, r.email FROM renewal_requests rr
             JOIN subscriptions s ON s.id = rr.subscription_id JOIN plans p ON p.id = s.plan_id LEFT JOIN readers r ON r.id = s.reader_id
             WHERE rr.status = 'envoyee' ORDER BY rr.due_at LIMIT 50"
        )->fetchAll();

        return array_map(fn ($r) => $r + ['due_local' => Time::local((string) $r['due_at'])], $rows);
    }

    private function attempt(ServerRequestInterface $request, ResponseInterface $response, callable $action): ResponseInterface
    {
        try {
            $this->session->flash($action(), 'success');
        } catch (SubscriptionRefused $e) {
            if ($e->getMessage() === 'forbidden') {
                throw new HttpForbiddenException($request, $e->messageIn('fr'));
            }
            $this->session->flash($e->messageIn('fr'), 'error');
        }

        return $this->back($response);
    }

    private function back(ResponseInterface $response): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', '/redaction/monetisation');
    }

    private function user(ServerRequestInterface $request): CurrentUser
    {
        return $request->getAttribute('user');
    }
}
