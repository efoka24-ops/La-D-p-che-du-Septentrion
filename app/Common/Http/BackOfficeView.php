<?php

declare(strict_types=1);

namespace App\Common\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Features;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/**
 * Rendu des pages du back-office : ajoute le compte connecté et un menu limité à ses droits.
 * Le contexte des gabarits ne contient jamais que ce que le rôle peut voir (constitution III).
 */
final class BackOfficeView
{
    /** Entrées du menu : [droit requis (« a|b » : l'un ou l'autre), lien, libellé, jalon facultatif]. Complété au fil des modules. */
    private const MENU = [
        ['editorial.read', '/redaction/tableau-de-bord', 'Tableau de bord'],
        ['audience.read', '/redaction/audience', 'Audience', Features::V3],
        ['editorial.read', '/redaction/articles', 'Articles'],
        ['editorial.write', '/redaction/fil-info', 'Fil info'],
        ['editorial.write', '/redaction/medias', 'Médiathèque'],
        ['editorial.review', '/redaction/mobile', 'À valider (téléphone)'],
        ['editorial.frontpage', '/redaction/une', 'La une'],
        ['editorial.review', '/redaction/dossiers', 'Dossiers'],
        ['editorial.review', '/redaction/auteurs', 'Auteurs'],
        ['sections.manage', '/redaction/rubriques', 'Rubriques'],
        ['reprise.follow|reprise.verify', '/redaction/reprise', 'Reprise'],
        ['comments.read', '/redaction/commentaires', 'Commentaires', Features::V2],
        ['newsletters.compose', '/redaction/lettres', 'Lettres', Features::V2],
        ['live.write', '/redaction/direct', 'Direct', Features::V3],
        ['monetisation.read', '/redaction/monetisation', 'Abonnements & publicité'],
        ['monetisation.read', '/redaction/publicite', 'Campagnes publicitaires'],
        ['users.manage', '/redaction/utilisateurs', 'Utilisateurs & rôles'],
        ['replies.manage', '/redaction/droits-de-reponse', 'Droits de réponse'],
        ['audit.read', '/redaction/audit', 'Journal d’audit'],
    ];

    public function __construct(private Twig $twig, private ?Features $features = null)
    {
    }

    /** @param array<string, mixed> $data */
    public function render(ServerRequestInterface $request, ResponseInterface $response, string $template, array $data = []): ResponseInterface
    {
        $user = $request->getAttribute('user');
        $path = $request->getUri()->getPath();
        $menu = [];
        if ($user instanceof CurrentUser) {
            foreach (self::MENU as $entry) {
                [$permission, $href, $label] = $entry;
                if (isset($entry[3]) && !($this->features?->enabled($entry[3]) ?? false)) {
                    continue; // jalon pas encore livré : entrée masquée
                }
                if (array_filter(explode('|', $permission), fn (string $p) => $user->can($p)) !== []) {
                    $menu[] = ['href' => $href, 'label' => $label, 'current' => str_starts_with($path, $href)];
                }
            }
        }

        return $this->twig->render($response, $template, $data + ['lang' => 'fr', 'current_user' => $user, 'menu' => $menu]);
    }

    /** Page sans compte connecté (connexion, invitation, installation). @param array<string, mixed> $data */
    public function guest(ResponseInterface $response, string $template, array $data = [], int $status = 200): ResponseInterface
    {
        return $this->twig->render($response->withStatus($status)->withHeader('Cache-Control', 'no-store'), $template, $data + ['lang' => 'fr']);
    }
}
