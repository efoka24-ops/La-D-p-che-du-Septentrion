<?php

declare(strict_types=1);

namespace App\Common\Audit\Http;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Journal d'audit, filtré selon le rôle (US6, scénario 9). */
final class AuditController
{
    private const DOMAIN_LABELS = [
        AuditLog::EDITORIAL => 'Rédaction',
        AuditLog::ADMINISTRATION => 'Administration',
        AuditLog::CONNEXION => 'Connexions',
        AuditLog::ABONNEMENT => 'Abonnements',
    ];

    public function __construct(private BackOfficeView $view, private AuditLog $audit)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $domains = AuditLog::domainsFor($user);
        $domain = (string) ($request->getQueryParams()['domaine'] ?? '');
        $domain = in_array($domain, $domains, true) ? $domain : null;

        $rows = array_map(function (array $row) {
            $row['fields'] = $row['fields'] ? implode(', ', (array) json_decode((string) $row['fields'], true)) : '';
            $row['domain_label'] = self::DOMAIN_LABELS[$row['domain']] ?? $row['domain'];

            return $row;
        }, $this->audit->visibleTo($user, $domain));

        return $this->view->render($request, $response, 'redaction/audit.twig', [
            'rows' => $rows,
            'domains' => array_intersect_key(self::DOMAIN_LABELS, array_flip($domains)),
            'domain' => $domain,
        ]);
    }
}
