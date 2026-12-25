<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Json;
use App\Common\Http\Session;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Media\MediaLibrary;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Médiathèque (écran BO-Medias, T037). */
final class MediaController
{
    public function __construct(private BackOfficeView $view, private MediaLibrary $library, private Session $session)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $q = $request->getQueryParams();
        $filters = ['kind' => (string) ($q['type'] ?? ''), 'q' => (string) ($q['q'] ?? ''), 'alerte' => (string) ($q['alerte'] ?? '')];

        return $this->view->render($request, $response, 'redaction/medias.twig', [
            'items' => $this->library->list($filters),
            'filters' => $filters,
            'rights' => MediaLibrary::RIGHTS,
            'can_manage' => $user->can('media.manage'),
        ]);
    }

    public function upload(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $file = $request->getUploadedFiles()['fichier'] ?? null;
        $body = (array) $request->getParsedBody();
        try {
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                throw ArticleRefused::invalid($file instanceof UploadedFileInterface && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'L’image dépasse 10 Mo : réduisez-la avant de l’importer.'
                    : 'Choisissez un fichier image.');
            }
            $path = (string) $file->getStream()->getMetadata('uri');
            $id = $this->library->import($user, $path, (string) $file->getClientFilename(), (string) $file->getClientMediaType(), $body);
            $this->session->flash('Image importée. Vérifiez la légende, le texte alternatif et le crédit dans les deux langues.', 'success');

            return $response->withStatus(303)->withHeader('Location', "/redaction/medias/$id");
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');

            return $response->withStatus(303)->withHeader('Location', '/redaction/medias');
        }
    }

    public function link(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        try {
            $id = $this->library->addLink($user, (string) ($body['url'] ?? ''), $body);
            $this->session->flash('Lien ajouté à la médiathèque.', 'success');

            return $response->withStatus(303)->withHeader('Location', "/redaction/medias/$id");
        } catch (ArticleRefused $e) {
            $this->session->flash($e->getMessage(), 'error');

            return $response->withStatus(303)->withHeader('Location', '/redaction/medias');
        }
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $media = $this->library->find((int) $args['id']) ?? throw new HttpNotFoundException($request);

        return $this->view->render($request, $response, 'redaction/media.twig', [
            'media' => $media,
            'usage' => $this->library->usage((int) $media['id']),
            'rights' => MediaLibrary::RIGHTS,
            'can_manage' => $user->can('media.manage'),
            'large' => $media['variants'] ? '/media/' . end($media['variants'])['path'] : null,
        ]);
    }

    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->guard($request, $response, (int) $args['id'], fn (CurrentUser $u, array $b) => $this->library->update($u, (int) $args['id'], $b), 'Fiche enregistrée.');
    }

    public function crop(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->guard($request, $response, (int) $args['id'], fn (CurrentUser $u, array $b) => $this->library->crop(
            $u,
            (int) $args['id'],
            (string) ($b['ratio'] ?? 'original'),
            (float) ($b['fx'] ?? 0.5),
            (float) ($b['fy'] ?? 0.5),
        ), 'Image recadrée : les tailles ont été refaites.');
    }

    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        try {
            $this->library->delete($user, (int) $args['id']);
            $this->session->flash('Média supprimé.', 'success');

            return $response->withStatus(303)->withHeader('Location', '/redaction/medias');
        } catch (ArticleRefused $e) {
            $this->session->flash($e->getMessage(), 'error');

            return $response->withStatus(303)->withHeader('Location', '/redaction/medias/' . (int) $args['id']);
        }
    }

    /** Sélecteur de l'éditeur : images, les plus récentes d'abord. */
    public function picker(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $items = $this->library->list(['kind' => 'image', 'q' => (string) ($request->getQueryParams()['q'] ?? '')], 48);

        return Json::respond($response, array_map(fn ($m) => $this->summary($m), $items));
    }

    public function json(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $media = $this->library->find((int) $args['id']) ?? throw new HttpNotFoundException($request);

        return Json::respond($response, $this->summary($media));
    }

    /** @return array<string, mixed> */
    private function summary(array $m): array
    {
        return [
            'id' => (int) $m['id'], 'thumb' => $m['thumb'], 'caption_fr' => $m['caption_fr'], 'alt_fr' => $m['alt_fr'],
            'credit' => $m['credit'], 'flags' => $m['flags'], 'width' => (int) $m['width'], 'height' => (int) $m['height'],
        ];
    }

    private function guard(ServerRequestInterface $request, ResponseInterface $response, int $id, \Closure $action, string $done): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        try {
            $action($user, (array) $request->getParsedBody());
            $this->session->flash($done, 'success');
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', "/redaction/medias/$id");
    }
}
