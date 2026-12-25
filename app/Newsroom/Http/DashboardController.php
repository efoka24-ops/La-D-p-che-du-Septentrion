<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Tableau de bord éditorial (page d'arrivée de la rédaction). Les compteurs d'articles arrivent
 * avec US2 ; le directeur de la publication y voit en plus les prix à valider (US12) et la reprise (US18).
 */
final class DashboardController
{
    public function __construct(private BackOfficeView $view)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');

        return $this->view->render($request, $response, 'redaction/tableau-de-bord.twig', [
            'show_prices' => $user->can('prices.validate'),
            'show_reprise' => $user->can('reprise.follow'),
        ]);
    }
}
