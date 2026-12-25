<?php

declare(strict_types=1);

namespace App\Ads\Http;

use App\Common\Http\BackOfficeView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * « Abonnements & publicité », page d'arrivée du commercial. Emplacements et campagnes (US13),
 * formules et prix (US12) s'y ajoutent ; aucune donnée éditoriale non publiée n'y figure.
 */
final class MonetisationController
{
    public function __construct(private BackOfficeView $view)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($request, $response, 'redaction/monetisation.twig');
    }
}
