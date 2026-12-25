<?php

declare(strict_types=1);

namespace App\Common\Auth\Http;

use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Common\Rbac\RoleAssignment;
use App\Common\Rbac\RoleChangeRefused;
use App\Common\Rbac\Roles;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/** Activation d'un compte invité : choix du mot de passe (lien valable 72 h). */
final class InvitationController
{
    public function __construct(private BackOfficeView $view, private RoleAssignment $roles, private Session $session)
    {
    }

    /** @param array{jeton:string} $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $invitation = $this->invitation($request, $args['jeton']);
        if ($invitation['used_at'] !== null || $invitation['expired']) {
            return $this->view->guest($response, 'redaction/invitation-expiree.twig', [], 410);
        }

        return $this->form($response, $invitation, null);
    }

    /** @param array{jeton:string} $args */
    public function accept(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $invitation = $this->invitation($request, $args['jeton']);
        if ($invitation['used_at'] !== null || $invitation['expired']) {
            return $this->view->guest($response, 'redaction/invitation-expiree.twig', [], 410);
        }
        $body = (array) $request->getParsedBody();
        try {
            $result = $this->roles->acceptInvitation(
                $args['jeton'],
                (string) ($body['password'] ?? ''),
                (string) ($body['password_confirm'] ?? ''),
                isset($body['phone']) ? (string) $body['phone'] : null,
                $request->getServerParams()['REMOTE_ADDR'] ?? null,
            );
        } catch (RoleChangeRefused $e) {
            return $this->form($response, $invitation, $e->getMessage());
        }

        if ($result['backup_codes'] !== null) {
            return $this->view->guest($response, 'redaction/codes-secours.twig', ['codes' => $result['backup_codes']]);
        }
        $this->session->flash('Votre compte est activé. Connectez-vous.', 'success');

        return $response->withStatus(302)->withHeader('Location', '/redaction/connexion');
    }

    /** @return array<string, mixed> */
    private function invitation(ServerRequestInterface $request, string $token): array
    {
        return $this->roles->findInvitation($token) ?? throw new HttpNotFoundException($request);
    }

    /** @param array<string, mixed> $invitation */
    private function form(ResponseInterface $response, array $invitation, ?string $error): ResponseInterface
    {
        return $this->view->guest($response, 'redaction/invitation.twig', [
            'name' => $invitation['name'],
            'email' => $invitation['email'],
            'role' => Roles::LABELS[$invitation['role_code']] ?? $invitation['role_code'],
            'needs_phone' => $invitation['needs_phone'] && $invitation['phone'] === null,
            'error' => $error,
        ]);
    }
}
