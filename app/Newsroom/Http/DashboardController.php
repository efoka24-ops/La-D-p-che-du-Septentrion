<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Http\BackOfficeView;
use App\Import\Reprise;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Articles\Status;
use App\Newsroom\Briefs\Briefs;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Tableau de bord éditorial (page d'arrivée de la rédaction) : articles par état, délai de traduction (US17)
 * et délai de parution des brèves (SC-009). Le directeur de la publication y voit en plus les prix et la reprise.
 */
final class DashboardController
{
    public function __construct(private BackOfficeView $view, private Articles $articles, private Briefs $briefs, private PDO $pdo, private Clock $clock, private ?Reprise $reprise = null)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $counts = $this->articles->countsFor($user);
        $brief = $this->briefs->averageDelay();

        return $this->view->render($request, $response, 'redaction/tableau-de-bord.twig', [
            'counts' => [
                ['Brouillons', $counts[Status::BROUILLON] ?? 0, Status::BROUILLON],
                ['Proposés', $counts[Status::PROPOSE] ?? 0, Status::PROPOSE],
                ['À relire', $counts[Status::RELECTURE] ?? 0, Status::RELECTURE],
                ['Validés', $counts[Status::VALIDE] ?? 0, Status::VALIDE],
                ['Programmés', $counts[Status::PROGRAMME] ?? 0, Status::PROGRAMME],
            ],
            'translation' => $this->translationDelay(),
            'brief_delay' => $brief === null ? null : (int) round($brief),
            'show_prices' => $user->can('prices.validate'),
            'show_reprise' => $user->can('reprise.follow'),
            'reprise' => $user->can('reprise.follow') && $this->reprise !== null ? $this->reprise->progress() : null,
        ]);
    }

    /**
     * Délai moyen entre la première et la seconde langue prête (titre, chapeau et texte), en minutes,
     * pour les articles natifs publiés depuis 30 jours.
     *
     * @return array{minutes: ?int, articles: int}
     */
    private function translationDelay(): array
    {
        $since = $this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "SELECT fr.ready_at AS fr, en.ready_at AS en FROM articles a
             JOIN article_translations fr ON fr.article_id = a.id AND fr.lang = 'fr'
             JOIN article_translations en ON en.article_id = a.id AND en.lang = 'en'
             WHERE a.origin = 'natif' AND a.first_published_at >= ? AND fr.ready_at IS NOT NULL AND en.ready_at IS NOT NULL"
        );
        $stmt->execute([$since]);
        $delays = array_map(fn ($r) => abs(strtotime($r['en'] . ' UTC') - strtotime($r['fr'] . ' UTC')), $stmt->fetchAll());

        return ['minutes' => $delays === [] ? null : (int) round(array_sum($delays) / count($delays) / 60), 'articles' => count($delays)];
    }
}
