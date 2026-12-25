<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Common\Auth\Users;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Workflow;

/** Publie un article complet dans les deux langues, par le circuit normal. */
trait Publishes
{
    protected function publishedIn(int $section, string $fr, string $en): int
    {
        $users = $this->service(Users::class);
        $journaliste = $users->current($this->makeUser(['journaliste'], sections: [$section]));
        $sr = $users->current($this->makeUser(['secretaire_redaction']));
        $rc = $users->current($this->makeUser(['redacteur_en_chef']));
        $articles = $this->service(Articles::class);
        $workflow = $this->service(Workflow::class);
        $id = $articles->create($journaliste, $section);
        foreach (['fr' => $fr, 'en' => $en] as $lang => $title) {
            $articles->save($journaliste, $id, $lang, ['title' => $title, 'lede' => 'Chapeau', 'blocks' => ['blocks' => [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Texte']]]]], false);
        }
        $articles->release($journaliste, $id);
        $workflow->propose($journaliste, $id);
        $workflow->startReview($sr, $id);
        $workflow->markReviewed($sr, $id, 'fr');
        $workflow->markReviewed($sr, $id, 'en');
        $workflow->validateAndPublish($rc, $id);

        return $id;
    }
}
