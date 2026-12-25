<?php

declare(strict_types=1);

namespace App\Common\Auth\Http;

use App\Common\Audit\AuditLog;
use App\Common\Auth\Authenticator;
use App\Common\Auth\BackupCodes;
use App\Common\Auth\CurrentUser;
use App\Common\Auth\SmsCode;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Common\Rbac\Roles;
use App\Integrations\Teeeotp\OtpUnavailable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Connexion au back-office : mot de passe, puis code SMS (ou code de secours) pour les rôles
 * sensibles. Pas de lien de connexion sans mot de passe.
 */
final class LoginController
{
    /** Délai pour saisir le code après le mot de passe. */
    private const PENDING = '-10 minutes';

    public function __construct(
        private BackOfficeView $view,
        private Session $session,
        private Authenticator $auth,
        private SmsCode $sms,
        private BackupCodes $backupCodes,
        private Users $users,
        private AuditLog $audit,
        private Clock $clock,
    ) {
    }

    public function home(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $landing = Roles::landing($user->roles);
        if ($landing === null) {
            return $this->view->render($request, $response->withStatus(403), 'redaction/sans-role.twig');
        }

        return $response->withStatus(302)->withHeader('Location', $landing);
    }

    public function form(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->guest($response, 'redaction/connexion.twig', ['email' => '', 'error' => null]);
    }

    public function login(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $email = trim((string) ($body['email'] ?? ''));
        [$status, $user] = $this->auth->attempt($email, (string) ($body['password'] ?? ''), $this->ip($request));

        if ($status !== Authenticator::OK || $user === null) {
            $error = $status === Authenticator::LOCKED
                ? 'Compte verrouillé après plusieurs échecs. Réessayez dans 15 minutes.'
                : 'E-mail ou mot de passe incorrect.';

            return $this->view->guest($response, 'redaction/connexion.twig', ['email' => $email, 'error' => $error], 200);
        }
        $this->session->regenerate();
        if (!$user->needsSmsCode()) {
            return $this->open($request, $response, $user);
        }

        $this->session->set('pending_user_id', $user->id);
        $this->session->set('pending_at', $this->clock->stamp());
        try {
            $this->sms->start($user);
            $this->session->set('pending_sms', true);
        } catch (OtpUnavailable) {
            $this->session->set('pending_sms', false);
        }

        return $response->withStatus(302)->withHeader('Location', '/redaction/connexion/code');
    }

    public function codeForm(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->pendingUser() === null) {
            return $response->withStatus(302)->withHeader('Location', '/redaction/connexion');
        }

        return $this->view->guest($response, 'redaction/connexion-code.twig', [
            'sms_sent' => (bool) $this->session->get('pending_sms'),
            'error' => null,
        ]);
    }

    public function code(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->pendingUser();
        if ($user === null) {
            $this->session->flash('Le délai est dépassé : reconnectez-vous.', 'warning');

            return $response->withStatus(302)->withHeader('Location', '/redaction/connexion');
        }
        $code = trim((string) (((array) $request->getParsedBody())['code'] ?? ''));

        if (BackupCodes::looksLikeBackupCode($code)) {
            if ($this->backupCodes->use($user->id, $code)) {
                return $this->open($request, $response, $user, true);
            }
            $result = SmsCode::INVALID;
            $this->audit->record($user->id, AuditLog::CONNEXION, 'connexion.code_secours_refuse', ip: $this->ip($request));
        } else {
            $result = $this->sms->verify($user->id, preg_replace('/\s/', '', $code) ?? '');
            if ($result === SmsCode::OK) {
                return $this->open($request, $response, $user);
            }
            $this->audit->record($user->id, AuditLog::CONNEXION, 'connexion.code_refuse', ip: $this->ip($request));
        }

        $error = match ($result) {
            SmsCode::EXPIRED => 'Code expiré. Reconnectez-vous pour en recevoir un nouveau, ou utilisez un code de secours.',
            SmsCode::TOO_MANY => 'Trop d’essais avec ce code. Reconnectez-vous pour en recevoir un nouveau, ou utilisez un code de secours.',
            SmsCode::UNAVAILABLE, SmsCode::NONE => 'Le code SMS ne peut pas être vérifié pour l’instant. Utilisez un code de secours.',
            default => 'Code incorrect.',
        };

        return $this->view->guest($response, 'redaction/connexion-code.twig', [
            'sms_sent' => (bool) $this->session->get('pending_sms'),
            'error' => $error,
        ]);
    }

    public function logout(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $id = $this->session->get('user_id');
        if (is_int($id)) {
            $this->audit->record($id, AuditLog::CONNEXION, 'deconnexion', ip: $this->ip($request));
        }
        $this->session->clear();
        $this->session->regenerate();

        return $response->withStatus(302)->withHeader('Location', '/redaction/connexion');
    }

    private function open(ServerRequestInterface $request, ResponseInterface $response, CurrentUser $user, bool $withBackupCode = false): ResponseInterface
    {
        $this->auth->complete($user, $this->ip($request), $withBackupCode);
        foreach (['pending_user_id', 'pending_at', 'pending_sms'] as $key) {
            $this->session->remove($key);
        }
        $this->session->regenerate();
        $this->session->set('user_id', $user->id);
        $this->session->set('last_seen', $this->clock->stamp());
        if ($withBackupCode) {
            $left = $this->backupCodes->remaining($user->id);
            $this->session->flash("Code de secours utilisé. Il vous en reste $left.", $left <= 3 ? 'warning' : 'info');
        }

        return $response->withStatus(302)->withHeader('Location', '/redaction');
    }

    private function pendingUser(): ?CurrentUser
    {
        $id = $this->session->get('pending_user_id');
        $at = (string) $this->session->get('pending_at', '');
        if (!is_int($id) || $at < $this->clock->stamp($this->clock->now()->modify(self::PENDING))) {
            return null;
        }
        $user = $this->users->current($id);

        return $user !== null && $user->isActive() ? $user : null;
    }

    private function ip(ServerRequestInterface $request): ?string
    {
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($ip) ? $ip : null;
    }
}
