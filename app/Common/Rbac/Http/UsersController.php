<?php

declare(strict_types=1);

namespace App\Common\Rbac\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Common\Rbac\RoleAssignment;
use App\Common\Rbac\RoleChangeRefused;
use App\Common\Rbac\Roles;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Écran « Utilisateurs & rôles » (T021, écran BO-Utilisateurs) : chaque action passe par RoleAssignment.
 * Ouvert à l'administrateur, au rédacteur en chef et au directeur de la publication.
 */
final class UsersController
{
    public function __construct(
        private BackOfficeView $view,
        private Users $users,
        private RoleAssignment $roles,
        private Session $session,
        private PDO $pdo,
    ) {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $actor */
        $actor = $request->getAttribute('user');
        $grantable = $this->roles->grantableRoles($actor);
        $sections = $this->pdo->query('SELECT id, name_fr FROM sections ORDER BY menu_order, name_fr')->fetchAll(PDO::FETCH_KEY_PAIR);

        $accounts = array_map(fn (array $u) => $u + [
            'role_labels' => array_map(fn (string $r) => Roles::LABELS[$r], $u['roles']),
            'section_names' => array_values(array_intersect_key($sections, array_flip($u['sections']))),
            'newsroom' => Roles::isNewsroom($u['roles']),
            'is_self' => $u['id'] === $actor->id,
            'is_director' => in_array(Roles::DP, $u['roles'], true),
        ], $this->users->all());

        return $this->view->render($request, $response, 'redaction/utilisateurs.twig', [
            'accounts' => $accounts,
            'grantable' => array_intersect_key(Roles::LABELS, array_flip($grantable)),
            'sections' => $sections,
            'can_set_sections' => $actor->has(Roles::RC) || $actor->has(Roles::DP),
            'matrix' => self::matrix(),
        ]);
    }

    public function invite(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();

        return $this->attempt($request, $response, function (CurrentUser $actor, ?string $ip) use ($body) {
            $this->roles->invite(
                $actor,
                (string) ($body['email'] ?? ''),
                (string) ($body['name'] ?? ''),
                isset($body['phone']) ? (string) $body['phone'] : null,
                (string) ($body['role'] ?? ''),
                array_map('intval', (array) ($body['sections'] ?? [])),
                $ip,
            );

            return 'Invitation envoyée (valable 72 heures).';
        });
    }

    /** @param array{id:string} $args */
    public function setRoles(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = (array) $request->getParsedBody();

        return $this->attempt($request, $response, function (CurrentUser $actor, ?string $ip) use ($body, $args) {
            $target = (int) $args['id'];
            // Les rôles que l'auteur ne gère pas sont conservés tels quels : le formulaire n'en montre pas les cases
            $kept = array_values(array_diff($this->users->rolesOf($target), $this->roles->grantableRoles($actor)));
            $chosen = array_values(array_intersect((array) ($body['roles'] ?? []), Roles::ALL));
            $this->roles->setRoles($actor, $target, array_values(array_unique([...$kept, ...$chosen])), $ip);
            if (array_key_exists('sections_sent', $body) && ($actor->has(Roles::RC) || $actor->has(Roles::DP)) && Roles::isNewsroom($this->users->rolesOf($target))) {
                $this->roles->setSections($actor, $target, array_map('intval', (array) ($body['sections'] ?? [])), $ip);
            }

            return 'Rôles mis à jour.';
        });
    }

    /** @param array{id:string} $args */
    public function suspend(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $actor, ?string $ip) use ($args) {
            $this->roles->suspend($actor, (int) $args['id'], $ip);

            return 'Compte suspendu.';
        });
    }

    /** @param array{id:string} $args */
    public function reactivate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $actor, ?string $ip) use ($args) {
            $this->roles->reactivate($actor, (int) $args['id'], $ip);

            return 'Compte réactivé.';
        });
    }

    /** @param callable(CurrentUser, ?string):string $change */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, callable $change): ResponseInterface
    {
        try {
            $this->session->flash($change($request->getAttribute('user'), $request->getServerParams()['REMOTE_ADDR'] ?? null), 'success');
        } catch (RoleChangeRefused $e) {
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', '/redaction/utilisateurs');
    }

    /** Matrice affichée sous la liste : qui attribue quoi. @return list<array{0:string, 1:string}> */
    private static function matrix(): array
    {
        return [
            ['Directeur de la publication', 'Installation par jeton TRU GROUP uniquement ; un seul compte actif'],
            ['Rédacteur en chef', 'Nommé ou retiré par le directeur de la publication'],
            ['Secrétaire de rédaction, journaliste, contributeur, modérateur', 'Rédacteur en chef ou directeur de la publication'],
            ['Administrateur, commercial', 'Administrateur'],
        ];
    }
}
