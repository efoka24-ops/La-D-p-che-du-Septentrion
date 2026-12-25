<?php

declare(strict_types=1);

namespace App\Readers\Newsletters\Http;

use App\Common\Http\Session;
use App\Public\Listings;
use App\Readers\Accounts\Http\AccountController;
use App\Readers\Newsletters\NewsletterRefused;
use App\Readers\Newsletters\Newsletters;
use App\Readers\Newsletters\NewsletterUrls;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Pages publiques des lettres (T080) : inscription ouverte à tous, confirmation et désabonnement
 * par lien. Les liens reçus par e-mail ouvrent une page avec un bouton (un robot qui suit les liens
 * ne confirme ni ne désabonne personne) ; le désabonnement en un clic des messageries (RFC 8058) poste directement.
 */
final class NewslettersController
{
    public function __construct(private Twig $view, private Newsletters $newsletters, private Listings $listings, private Session $session)
    {
    }

    public function form(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->render($response, 'public/lettres/inscription.twig', $lang, ['done' => false]);
    }

    public function subscribe(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $codes = array_values(array_filter((array) ($body['lists'] ?? []), 'is_string'));
        try {
            $readerId = $this->session->get(AccountController::SESSION_KEY);
            $this->newsletters->subscribe((string) ($body['email'] ?? ''), (string) ($body['lang'] ?? $lang), $codes, !empty($body['consent']), is_int($readerId) ? $readerId : null);
        } catch (NewsletterRefused $e) {
            return $this->render($response->withStatus(422), 'public/lettres/inscription.twig', $lang, [
                'done' => false, 'error' => $e->getMessage(), 'old' => ['email' => mb_substr((string) ($body['email'] ?? ''), 0, 190), 'lists' => $codes],
            ]);
        }

        return $this->render($response, 'public/lettres/inscription.twig', $lang, ['done' => true]);
    }

    /** @param array<string, string> $args */
    public function confirmPage(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $valid = $this->newsletters->byToken($args['token']) !== null;

        return $this->render($response->withStatus($valid ? 200 : 410), 'public/lettres/lien.twig', $lang, ['mode' => 'confirm', 'valid' => $valid, 'done' => false]);
    }

    /** @param array<string, string> $args */
    public function confirm(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $subscriber = $this->newsletters->confirm($args['token']);
        $lang = $subscriber['lang'] ?? $lang;

        return $this->render($response->withStatus($subscriber ? 200 : 410), 'public/lettres/lien.twig', (string) $lang, ['mode' => 'confirm', 'valid' => $subscriber !== null, 'done' => $subscriber !== null]);
    }

    /** @param array<string, string> $args */
    public function unsubscribePage(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $subscriber = $this->newsletters->byUnsubscribeToken($args['token']);

        return $this->render($response->withStatus($subscriber ? 200 : 404), 'public/lettres/lien.twig', $lang, [
            'mode' => 'unsubscribe', 'valid' => $subscriber !== null, 'done' => false,
            'list_name' => $this->newsletters->listName($args['list'], $lang), 'all' => $args['list'] === Newsletters::ALL_LISTS,
            'all_url' => NewsletterUrls::to($lang, 'unsubscribe') . '/' . $args['token'] . '/' . Newsletters::ALL_LISTS,
        ]);
    }

    /** Désabonnement immédiat : bouton de la page ou « List-Unsubscribe=One-Click » de la messagerie. @param array<string, string> $args */
    public function unsubscribe(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        if (!$this->newsletters->unsubscribe($args['token'], $args['list'])) {
            throw new HttpNotFoundException($request);
        }

        return $this->render($response, 'public/lettres/lien.twig', $lang, [
            'mode' => 'unsubscribe', 'valid' => true, 'done' => true,
            'list_name' => $this->newsletters->listName($args['list'], $lang), 'all' => $args['list'] === Newsletters::ALL_LISTS, 'all_url' => '',
        ]);
    }

    /** @param array<string, mixed> $data */
    private function render(ResponseInterface $response, string $template, string $lang, array $data): ResponseInterface
    {
        $lang = $lang === 'en' ? 'en' : 'fr';

        return $this->view->render(
            $response->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex'),
            $template,
            $data + [
                'lang' => $lang,
                'sections' => $this->listings->menu($lang),
                'lists' => $this->newsletters->lists($lang),
                'form_url' => NewsletterUrls::to($lang, 'home'),
                'alternates' => ['fr' => NewsletterUrls::to('fr', 'home'), 'en' => NewsletterUrls::to('en', 'home')],
                'error' => $data['error'] ?? null,
                'old' => $data['old'] ?? ['email' => '', 'lists' => [Newsletters::MORNING]],
            ]
        );
    }
}
