<?php

declare(strict_types=1);

namespace App\Readers\Accounts\Http;

use App\Common\Auth\SmsCode;
use App\Common\Http\Session;
use App\Public\Listings;
use App\Readers\Accounts\ReaderRefused;
use App\Readers\Accounts\Readers;
use App\Readers\Accounts\ReaderUrls;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/**
 * Espace lecteur (T074) : /compte en français, /en/account en anglais. Pages personnelles :
 * jamais en cache (no-store) ni indexées. La session lecteur tient dans « reader_id ».
 */
final class AccountController
{
    public const SESSION_KEY = 'reader_id';

    public function __construct(private Twig $view, private Readers $readers, private Session $session, private Listings $listings)
    {
    }

    public function home(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->current();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }

        return $this->render($response, 'public/compte/espace.twig', $lang, 'home', ['reader' => $reader]);
    }

    public function signupForm(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->render($response, 'public/compte/formulaire.twig', $lang, 'signup', ['mode' => 'signup']);
    }

    public function signup(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        try {
            $id = $this->readers->register($body, $lang);
        } catch (ReaderRefused $e) {
            return $this->render($response->withStatus(422), 'public/compte/formulaire.twig', $lang, 'signup', [
                'mode' => 'signup',
                'error' => $e->messageIn($lang),
                'old' => array_intersect_key($body, array_flip(['name', 'email', 'phone'])),
            ]);
        }
        $this->signIn($id);

        return $this->redirect($response, ReaderUrls::to($lang, 'verify'));
    }

    public function loginForm(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->render($response, 'public/compte/formulaire.twig', $lang, 'login', ['mode' => 'login']);
    }

    public function login(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $email = (string) ($body['email'] ?? '');
        [$status, $id] = $this->readers->authenticate($email, (string) ($body['password'] ?? ''));
        if ($status !== Readers::OK || $id === null) {
            $en = $lang === 'en';
            $error = $status === Readers::LOCKED
                ? ($en ? 'Account locked for 15 minutes after 5 failed attempts.' : 'Compte verrouillé 15 minutes après 5 essais manqués.')
                : ($en ? 'Incorrect e-mail or password.' : 'E-mail ou mot de passe incorrect.');

            return $this->render($response->withStatus(422), 'public/compte/formulaire.twig', $lang, 'login', [
                'mode' => 'login', 'error' => $error, 'old' => ['email' => Readers::plainLine($email, 190)],
            ]);
        }
        $this->signIn($id);

        return $this->redirect($response, ReaderUrls::to($lang, 'home'));
    }

    public function logout(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $this->session->remove(self::SESSION_KEY);
        $this->session->regenerate();

        return $this->redirect($response, $lang === 'en' ? '/en/' : '/');
    }

    public function verifyForm(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->current();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }

        return $this->render($response, 'public/compte/verification.twig', $lang, 'verify', ['reader' => $reader]);
    }

    public function verify(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->current();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }
        $en = $lang === 'en';
        $result = $this->readers->verifyPhone((int) $reader['id'], (string) (((array) $request->getParsedBody())['code'] ?? ''));
        if ($result === SmsCode::OK) {
            $this->session->flash($en ? 'Your number is verified.' : 'Votre numéro est vérifié.', 'success');

            return $this->redirect($response, ReaderUrls::to($lang, 'home'));
        }
        $this->session->flash(match ($result) {
            SmsCode::EXPIRED, SmsCode::NONE => $en ? 'This code has expired: ask for a new one.' : 'Ce code a expiré : demandez-en un nouveau.',
            SmsCode::TOO_MANY => $en ? 'Too many attempts: ask for a new code.' : 'Trop d’essais : demandez un nouveau code.',
            SmsCode::UNAVAILABLE => $en ? 'The text message service is not responding: try again shortly.' : 'Le service SMS ne répond pas : réessayez dans un instant.',
            default => $en ? 'Incorrect code.' : 'Code incorrect.',
        }, 'error');

        return $this->redirect($response, ReaderUrls::to($lang, 'verify'));
    }

    public function resend(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->current();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }
        try {
            if (($reader['phone_verified_at'] ?? null) === null) {
                $this->readers->sendPhoneCode((int) $reader['id']);
                $this->session->flash($lang === 'en' ? 'A new code has been sent by text message.' : 'Un nouveau code est parti par SMS.', 'success');
            }
            if (($reader['email_verified_at'] ?? null) === null && (((array) $request->getParsedBody())['email'] ?? '') === '1') {
                $this->readers->sendEmailLink((int) $reader['id']);
            }
        } catch (ReaderRefused $e) {
            $this->session->flash($e->messageIn($lang), 'error');
        }

        return $this->redirect($response, ReaderUrls::to($lang, 'verify'));
    }

    /** @param array<string, string> $args */
    public function confirmEmail(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $en = $lang === 'en';
        $ok = $this->readers->confirmEmail((string) $args['token']) !== null;
        $this->session->flash(
            $ok ? ($en ? 'Your e-mail address is confirmed.' : 'Votre adresse e-mail est confirmée.') : (new ReaderRefused('link'))->messageIn($lang),
            $ok ? 'success' : 'error'
        );

        return $this->redirect($response, ReaderUrls::to($lang, $this->current() ? 'home' : 'login'));
    }

    public function forgotForm(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->render($response, 'public/compte/formulaire.twig', $lang, 'forgot', ['mode' => 'forgot']);
    }

    public function forgot(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $this->readers->requestReset((string) (((array) $request->getParsedBody())['email'] ?? ''));
        $en = $lang === 'en';

        return $this->render($response, 'public/compte/message.twig', $lang, 'forgot', [
            'title' => $en ? 'Check your e-mail' : 'Consultez vos e-mails',
            'message' => $en
                ? 'If an account exists for this address, an e-mail with a link valid for one hour has been sent.'
                : 'Si un compte existe pour cette adresse, un e-mail avec un lien valable une heure vient de partir.',
        ]);
    }

    /** @param array<string, string> $args */
    public function resetForm(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        if (!$this->readers->resetIsValid((string) $args['token'])) {
            return $this->invalidLink($response, $lang);
        }

        return $this->render($response, 'public/compte/formulaire.twig', $lang, 'forgot', ['mode' => 'reset', 'token' => $args['token']]);
    }

    /** @param array<string, string> $args */
    public function reset(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        try {
            $this->readers->resetPassword((string) $args['token'], (string) ($body['password'] ?? ''), (string) ($body['password_confirm'] ?? ''));
        } catch (ReaderRefused $e) {
            if ($e->key === 'link') {
                return $this->invalidLink($response, $lang);
            }

            return $this->render($response->withStatus(422), 'public/compte/formulaire.twig', $lang, 'forgot', [
                'mode' => 'reset', 'token' => $args['token'], 'error' => $e->messageIn($lang),
            ]);
        }
        $this->session->flash($lang === 'en' ? 'Your password has been changed: sign in.' : 'Votre mot de passe est changé : connectez-vous.', 'success');

        return $this->redirect($response, ReaderUrls::to($lang, 'login'));
    }

    public function profile(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->current();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }
        $body = (array) $request->getParsedBody();
        $newLang = ($body['lang'] ?? $lang) === 'en' ? 'en' : 'fr';
        try {
            $this->readers->updateProfile((int) $reader['id'], (string) ($body['name'] ?? ''), $newLang);
            $this->session->flash($newLang === 'en' ? 'Profile saved.' : 'Profil enregistré.', 'success');
        } catch (ReaderRefused $e) {
            $this->session->flash($e->messageIn($lang), 'error');
            $newLang = $lang;
        }

        return $this->redirect($response, ReaderUrls::to($newLang, 'home'));
    }

    public function delete(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $reader = $this->current();
        if ($reader === null) {
            return $this->redirect($response, ReaderUrls::to($lang, 'login'));
        }
        try {
            $this->readers->delete((int) $reader['id'], (string) (((array) $request->getParsedBody())['password'] ?? ''));
        } catch (ReaderRefused $e) {
            $this->session->flash($e->messageIn($lang), 'error');

            return $this->redirect($response, ReaderUrls::to($lang, 'home'));
        }
        $this->session->remove(self::SESSION_KEY);
        $en = $lang === 'en';

        return $this->render($response, 'public/compte/message.twig', $lang, 'home', [
            'title' => $en ? 'Account deleted' : 'Compte supprimé',
            'message' => $en ? 'Your account and your personal data have been deleted.' : 'Votre compte et vos données personnelles sont effacés.',
        ]);
    }

    /** @return array<string, mixed>|null */
    private function current(): ?array
    {
        $id = $this->session->get(self::SESSION_KEY);

        return is_int($id) ? $this->readers->find($id) : null;
    }

    private function signIn(int $id): void
    {
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $id);
    }

    private function invalidLink(ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->render($response->withStatus(410), 'public/compte/message.twig', $lang, 'forgot', [
            'title' => $lang === 'en' ? 'Link expired' : 'Lien expiré',
            'message' => (new ReaderRefused('link'))->messageIn($lang),
        ]);
    }

    private function redirect(ResponseInterface $response, string $to): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', $to)->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed> $data */
    private function render(ResponseInterface $response, string $template, string $lang, string $page, array $data = []): ResponseInterface
    {
        return $this->view->render(
            $response->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow'),
            $template,
            $data + [
                'lang' => $lang,
                'sections' => $this->listings->menu($lang),
                'urls' => ReaderUrls::all($lang),
                'alternates' => ['fr' => ReaderUrls::to('fr', $page), 'en' => ReaderUrls::to('en', $page)],
                'flash' => $this->session->takeFlash(),
                'error' => $data['error'] ?? null,
                'old' => $data['old'] ?? [],
                'reader' => $data['reader'] ?? null,
            ]
        );
    }
}
