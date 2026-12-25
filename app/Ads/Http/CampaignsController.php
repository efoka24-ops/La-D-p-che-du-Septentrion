<?php

declare(strict_types=1);

namespace App\Ads\Http;

use App\Ads\AdRefused;
use App\Ads\AdStats;
use App\Ads\Campaigns;
use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Common\Time;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Écran Publicité du commercial (T064, T065) : campagnes, visuels, affichages et clics par jour. */
final class CampaignsController
{
    private const FIELDS = ['slot', 'advertiser', 'name', 'link_url', 'alt_fr', 'alt_en', 'lang', 'starts_on', 'ends_on', 'weight'];

    public function __construct(private BackOfficeView $view, private Campaigns $campaigns, private AdStats $stats, private Session $session)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $totals = $this->stats->totals();
        $rows = array_map(function (array $c) use ($totals) {
            $t = $totals[(int) $c['id']] ?? ['impressions' => 0, 'clicks' => 0];

            return $c + $t + ['rate' => AdStats::rate($t['impressions'], $t['clicks'])];
        }, $this->campaigns->all());

        return $this->view->render($request, $response, 'redaction/publicite.twig', [
            'campaigns' => $rows,
            'slots' => $this->campaigns->slots(),
            'can_manage' => $this->user($request)->can('monetisation.manage'),
        ]);
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $today = $this->today();

        return $this->view->render($request, $response, 'redaction/publicite-campagne.twig', [
            'campaign' => null,
            'form' => ['slot' => 'pave', 'lang' => 'tous', 'weight' => 1, 'starts_on' => $today, 'ends_on' => $today] + array_fill_keys(self::FIELDS, ''),
            'slots' => $this->campaigns->slots(),
            'langs' => Campaigns::LANGS,
            'stats' => [],
            'can_manage' => true,
        ]);
    }

    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $id = $this->campaigns->create($this->user($request), $this->fields($request), $this->upload($request) ?? '');
            $this->session->flash('Campagne enregistrée. Elle s’affichera aux dates prévues.', 'success');

            return $this->redirect($response, "/redaction/publicite/$id");
        } catch (AdRefused $e) {
            return $this->refused($request, $response, $e, '/redaction/publicite/nouvelle');
        }
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $campaign = $this->campaigns->find((int) $args['id']) ?? throw new HttpNotFoundException($request);
        $stats = array_map(fn ($d) => $d + [
            'day_local' => (new \DateTimeImmutable($d['day']))->format('d/m/Y'),
            'rate' => AdStats::rate($d['impressions'], $d['clicks']),
        ], $this->stats->daily((int) $campaign['id']));

        return $this->view->render($request, $response, 'redaction/publicite-campagne.twig', [
            'campaign' => $campaign,
            'form' => array_intersect_key($campaign, array_flip(self::FIELDS)),
            'slots' => $this->campaigns->slots(),
            'langs' => Campaigns::LANGS,
            'stats' => $stats,
            'total' => [
                'impressions' => array_sum(array_column($stats, 'impressions')),
                'clicks' => array_sum(array_column($stats, 'clicks')),
                'rate' => AdStats::rate(array_sum(array_column($stats, 'impressions')), array_sum(array_column($stats, 'clicks'))),
            ],
            'can_manage' => $this->user($request)->can('monetisation.manage'),
        ]);
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];
        try {
            $this->campaigns->update($this->user($request), $id, $this->fields($request), $this->upload($request));
            $this->session->flash('Campagne enregistrée.', 'success');
        } catch (AdRefused $e) {
            return $this->refused($request, $response, $e, "/redaction/publicite/$id");
        }

        return $this->redirect($response, "/redaction/publicite/$id");
    }

    /** @param array<string, string> $args */
    public function status(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];
        $status = (string) (((array) $request->getParsedBody())['status'] ?? '');
        try {
            $this->campaigns->setStatus($this->user($request), $id, $status);
            $this->session->flash($status === 'suspendue' ? 'Campagne suspendue : elle ne s’affiche plus.' : 'Campagne réactivée.', 'success');
        } catch (AdRefused $e) {
            return $this->refused($request, $response, $e, "/redaction/publicite/$id");
        }

        return $this->redirect($response, "/redaction/publicite/$id");
    }

    private function user(ServerRequestInterface $request): CurrentUser
    {
        return $request->getAttribute('user');
    }

    /** @return array<string, mixed> */
    private function fields(ServerRequestInterface $request): array
    {
        return array_intersect_key((array) $request->getParsedBody(), array_flip(self::FIELDS));
    }

    /** Chemin du visuel envoyé, null sans fichier. */
    private function upload(ServerRequestInterface $request): ?string
    {
        $file = $request->getUploadedFiles()['visuel'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw AdRefused::invalid(in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Le visuel dépasse 300 Ko.' : 'Le visuel n’a pas pu être envoyé.');
        }

        return (string) $file->getStream()->getMetadata('uri');
    }

    private function refused(ServerRequestInterface $request, ResponseInterface $response, AdRefused $e, string $back): ResponseInterface
    {
        if ($e->getCode() === 403) {
            throw new HttpForbiddenException($request, $e->getMessage());
        }
        $this->session->flash($e->getMessage(), 'error');

        return $this->redirect($response, $back);
    }

    private function redirect(ResponseInterface $response, string $to): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', $to);
    }

    private function today(): string
    {
        return Time::local(gmdate('Y-m-d H:i:s'), 'Y-m-d');
    }
}
