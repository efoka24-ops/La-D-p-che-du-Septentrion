<?php

declare(strict_types=1);

namespace App\Common\Auth\Http;

use App\Common\Auth\Installation;
use App\Common\Http\BackOfficeView;
use App\Common\Rbac\RoleChangeRefused;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/** /installation/{jeton} : invisible (404) sans jeton valide et inutilisé. */
final class InstallationController
{
    public function __construct(private BackOfficeView $view, private Installation $installation)
    {
    }

    /** @param array{jeton:string} $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->guard($request, $args['jeton']);

        return $this->form($response, [], null);
    }

    /** @param array{jeton:string} $args */
    public function install(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->guard($request, $args['jeton']);
        $form = array_map('strval', array_filter((array) $request->getParsedBody(), 'is_scalar'));
        try {
            $result = $this->installation->run($args['jeton'], $form, $request->getServerParams()['REMOTE_ADDR'] ?? null);
        } catch (RoleChangeRefused $e) {
            unset($form['dp_password'], $form['dp_password_confirm']);

            return $this->form($response, $form, $e->getMessage());
        }

        return $this->view->guest($response, 'redaction/installation-faite.twig', [
            'codes' => $result['backup_codes'],
            'chief_editor' => $result['chief_editor_invited'],
            'admin' => $result['admin_invited'],
        ]);
    }

    private function guard(ServerRequestInterface $request, string $token): void
    {
        if (!$this->installation->accepts($token)) {
            throw new HttpNotFoundException($request);
        }
    }

    /** @param array<string, string> $values */
    private function form(ResponseInterface $response, array $values, ?string $error): ResponseInterface
    {
        return $this->view->guest($response, 'redaction/installation.twig', [
            'values' => $values,
            'error' => $error,
            'needs_chief_editor' => $this->installation->needsChiefEditor(),
            'needs_admin' => $this->installation->needsAdministrator(),
            'replaces_director' => $this->installation->replacesDirector(),
        ]);
    }
}
