<?php

declare(strict_types=1);

namespace App\Import\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Common\Time;
use App\Import\Reprise;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Status;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * Écran BO-Reprise (T069) : suivi par lot (directeur de la publication, rédacteur en chef),
 * vérification article par article (secrétariat, rédacteur en chef), lancement d'un import,
 * crédit par défaut et mise en ligne du lot (rédacteur en chef).
 */
final class RepriseController
{
    public function __construct(private BackOfficeView $view, private Reprise $reprise, private PDO $pdo, private Session $session)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->allowed($request);

        return $this->view->render($request, $response, 'redaction/reprise.twig', [
            'batches' => array_map(fn ($b) => $b + ['created_local' => Time::local($b['created_at'])], $this->reprise->batches()),
            'progress' => $this->reprise->progress(),
            'can_manage' => $user->can('reprise.manage'),
            'sections' => $user->can('reprise.manage') ? $this->pdo->query('SELECT id, name_fr, parent_id FROM sections ORDER BY parent_id IS NOT NULL, menu_order, id')->fetchAll() : [],
            'formats' => Reprise::FORMATS,
        ]);
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->allowed($request);
        $batch = $this->reprise->batch((int) $args['id']) ?? throw new HttpNotFoundException($request);
        $status = (string) ($request->getQueryParams()['statut'] ?? Status::A_VERIFIER);

        return $this->view->render($request, $response, 'redaction/reprise-lot.twig', [
            'batch' => $batch + ['created_local' => Time::local($batch['created_at']), 'published_local' => Time::local($batch['published_at'])],
            'articles' => array_map(fn ($a) => $a + ['original_local' => Time::local($a['original_published_at'], 'd/m/Y')], $this->reprise->articlesOf((int) $batch['id'], $status === 'tous' ? '' : $status)),
            'errors' => $this->reprise->errors((int) $batch['id']),
            'status' => $status,
            'labels' => [Status::A_VERIFIER => 'À vérifier', Status::RENVOYE => 'Renvoyés', Status::VERIFIE => 'Vérifiés', Status::PUBLIE => 'En ligne', 'tous' => 'Tous'],
            'can_verify' => $user->can('reprise.verify'),
            'can_manage' => $user->can('reprise.manage'),
        ]);
    }

    public function launch(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $file = $request->getUploadedFiles()['fichier'] ?? null;
        $body = (array) $request->getParsedBody();

        return $this->attempt($request, $response, '/redaction/reprise', function (CurrentUser $user) use ($file, $body) {
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                throw ArticleRefused::invalid($file instanceof UploadedFileInterface && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'Le fichier dépasse la taille permise par l’hébergement : découpez le lot.'
                    : 'Choisissez le fichier du lot à importer.');
            }
            $id = $this->reprise->launch($user, (string) $file->getStream()->getMetadata('uri'), (string) $file->getClientFilename(), $body);

            return ["Lot n° $id lancé : l’import tourne en tâche de fond, par paquets de " . Reprise::PACKET . ' articles.', "/redaction/reprise/lots/$id"];
        });
    }

    /** @param array<string, string> $args */
    public function credit(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];
        $credit = (string) (((array) $request->getParsedBody())['default_credit'] ?? '');

        return $this->attempt($request, $response, "/redaction/reprise/lots/$id", function (CurrentUser $user) use ($id, $credit) {
            $n = $this->reprise->setCredit($user, $id, $credit);

            return ["Crédit par défaut enregistré : $n image(s) sans crédit complétée(s)."];
        });
    }

    /** @param array<string, string> $args */
    public function publish(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];

        return $this->attempt($request, $response, "/redaction/reprise/lots/$id", function (CurrentUser $user) use ($id) {
            $n = $this->reprise->publishBatch($user, $id);

            return ["$n article(s) vérifié(s) mis en ligne à leur date d’origine."];
        });
    }

    /** @param array<string, string> $args */
    public function verify(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];

        return $this->attempt($request, $response, $this->back($id), function (CurrentUser $user) use ($id) {
            $this->reprise->verify($user, $id);

            return ['Article marqué vérifié.'];
        });
    }

    /** @param array<string, string> $args */
    public function sendBack(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];
        $reason = (string) (((array) $request->getParsedBody())['reason'] ?? '');

        return $this->attempt($request, $response, $this->back($id), function (CurrentUser $user) use ($id, $reason) {
            $this->reprise->sendBack($user, $id, $reason);

            return ['Article renvoyé avec son motif.'];
        });
    }

    /** Suivi : directeur de la publication et rédacteur en chef ; vérification : secrétariat. */
    private function allowed(ServerRequestInterface $request): CurrentUser
    {
        $user = $request->getAttribute('user');
        if (!$user instanceof CurrentUser || !($user->can('reprise.follow') || $user->can('reprise.verify'))) {
            throw new HttpForbiddenException($request);
        }

        return $user;
    }

    private function back(int $articleId): string
    {
        $stmt = $this->pdo->prepare('SELECT import_batch_id FROM articles WHERE id = ?');
        $stmt->execute([$articleId]);
        $batch = (int) $stmt->fetchColumn();

        return $batch > 0 ? "/redaction/reprise/lots/$batch" : '/redaction/reprise';
    }

    /** @param callable(CurrentUser): array{0: string, 1?: string} $action message et page de retour */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, string $back, callable $action): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        try {
            $result = $action($user);
            $this->session->flash($result[0], 'success');
            $back = $result[1] ?? $back;
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', $back);
    }
}
