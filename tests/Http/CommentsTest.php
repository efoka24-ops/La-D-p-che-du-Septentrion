<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Newsroom\Sections\Sections;
use App\Readers\Accounts\Readers;
use App\Readers\Comments\Comments;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/**
 * T078 (US10, FR-010, FR-022) : commentaires en texte brut, réservés aux lecteurs vérifiés,
 * modération avant ou après, masquage au seuil de signalements, fermeture, anti-robot,
 * droits de modération, rien avant la V2, page article toujours en cache.
 */
final class CommentsTest extends AppTestCase
{
    use Publishes;

    private int $article;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure(['FEATURES_V2' => '1']);
        $rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $section = $this->service(Sections::class)->create($rc, ['name_fr' => 'Société', 'name_en' => 'Society']);
        $this->article = $this->publishedIn($section, 'Le marché de Maroua rouvre', 'Maroua market reopens');
        $this->url = '/societe/le-marche-de-maroua-rouvre';
    }

    // Outils

    private function reader(string $email = 'awa@exemple.test', bool $verified = true): int
    {
        static $n = 0;
        $n++;
        $now = $this->clock->stamp();
        $this->pdo->prepare(
            "INSERT INTO readers (email, phone, name, password_hash, lang, email_verified_at, phone_verified_at, status, consent_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'fr', ?, ?, 'actif', ?, ?, ?)"
        )->execute([$email, '+2376990000' . str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'Lecteur ' . $n, $this->passwords->hash(self::PASSWORD), $verified ? $now : null, $verified ? $now : null, $now, $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    private function signInReader(?int $id): void
    {
        $this->session->remove('user_id');
        $id === null ? $this->session->remove('reader_id') : $this->session->set('reader_id', $id);
    }

    private function signInStaff(int $userId): void
    {
        $this->session->remove('reader_id');
        $this->loginAs($userId);
    }

    private function fragment(string $lang = 'fr'): ResponseInterface
    {
        return $this->get(($lang === 'en' ? '/en/comments/' : '/commentaires/') . $this->article);
    }

    /** Ouvre le formulaire, attend comme un humain, envoie. */
    private function comment(string $body, array $extra = [], string $wait = '+10 seconds'): ResponseInterface
    {
        preg_match('/name="t" value="([^"]+)"/', $this->body($this->fragment()), $m);
        $this->clock->advance($wait);

        return $this->submit('/commentaires/' . $this->article, $extra + ['body' => $body, 't' => $m[1] ?? '', 'site' => '']);
    }

    /** @return list<array<string, mixed>> */
    private function stored(): array
    {
        return $this->pdo->query('SELECT * FROM comments ORDER BY id')->fetchAll();
    }

    private function moderator(): int
    {
        return $this->makeUser(['moderateur']);
    }

    // Jalon : rien avant la V2

    public function testNothingExistsBeforeV2(): void
    {
        $this->configure(['FEATURES_V2' => '0']);
        self::assertStringNotContainsString('data-comments', $this->body($this->get($this->url)));
        self::assertSame(404, $this->fragment()->getStatusCode());
        $this->signInReader($this->reader());
        self::assertContains($this->submit('/commentaires/' . $this->article, ['body' => 'Bonjour'])->getStatusCode(), [404, 405], 'adresse absente (la route article n’accepte que GET)');
        self::assertSame([], $this->stored());
        $this->signInStaff($this->moderator());
        self::assertSame(404, $this->get('/redaction/commentaires')->getStatusCode());
        self::assertStringNotContainsString('/redaction/commentaires', $this->body($this->get('/redaction/tableau-de-bord')), 'pas d’entrée de menu');
    }

    // La page article reste en cache : les commentaires arrivent à part, après le texte

    public function testArticlePageOnlyHasAPlaceholderAndCommentsComeAsNoStoreFragment(): void
    {
        $page = $this->body($this->get($this->url));
        self::assertStringContainsString('data-comments="/commentaires/' . $this->article . '"', $page);
        self::assertGreaterThan(strpos($page, 'article__body'), strpos($page, 'data-comments'), 'après le texte');
        self::assertStringContainsString('data-comments="/en/comments/' . $this->article . '"', $this->body($this->get('/en/society/maroua-market-reopens')));

        $this->pdo->prepare("INSERT INTO comments (article_id, reader_id, lang, body, status, created_at) VALUES (?, NULL, 'fr', 'Bonne nouvelle pour les commerçants', 'publie', ?)")
            ->execute([$this->article, $this->clock->stamp()]);
        self::assertStringNotContainsString('Bonne nouvelle', $this->body($this->get($this->url)), 'aucun commentaire dans la page mise en cache');

        $fragment = $this->fragment();
        self::assertSame(200, $fragment->getStatusCode());
        self::assertStringContainsString('no-store', $fragment->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Bonne nouvelle pour les commerçants', $this->body($fragment));
        self::assertStringNotContainsString('Bonne nouvelle', $this->body($this->fragment('en')), 'chaque langue a ses commentaires');
        self::assertStringContainsString('data-comments', (string) file_get_contents(\App\Kernel::ROOT . '/public/assets/js/site.js'));
    }

    // Scénario 1 : modération avant (par défaut) ou après publication

    public function testCommentWaitsForModerationThenAppears(): void
    {
        $this->signInReader($this->reader());
        self::assertRedirect($this->url . '#commentaires', $this->comment('Bonne nouvelle pour les commerçants.'));
        self::assertSame(Comments::PENDING, $this->stored()[0]['status']);
        self::assertStringContainsString('après relecture par la modération', $this->body($this->fragment()));
        self::assertStringNotContainsString('Bonne nouvelle', $this->body($this->fragment()));

        $this->signInStaff($this->moderator());
        $queue = $this->body($this->get('/redaction/commentaires'));
        self::assertStringContainsString('Bonne nouvelle pour les commerçants.', $queue);
        self::assertStringContainsString('Le marché de Maroua rouvre', $queue);
        self::assertRedirect('/redaction/commentaires', $this->submit('/redaction/commentaires/' . $this->stored()[0]['id'] . '/publier'));
        self::assertCount(1, $this->audit('commentaire.publication'));

        $this->signInReader(null);
        self::assertStringContainsString('Bonne nouvelle pour les commerçants.', $this->body($this->fragment()));
    }

    public function testEditorInChiefCanPublishCommentsBeforeModeration(): void
    {
        $this->signInStaff($this->makeUser(['secretaire_redaction']));
        self::assertSame(403, $this->submit('/redaction/commentaires/reglage', ['mode' => 'apres'])->getStatusCode(), 'réglage réservé au rédacteur en chef');

        $this->signInStaff($this->makeUser(['redacteur_en_chef']));
        $this->submit('/redaction/commentaires/reglage', ['mode' => 'apres']);
        self::assertSame('apres', $this->service(Comments::class)->mode());
        self::assertCount(1, $this->audit('commentaires.reglage'));

        $this->signInReader($this->reader());
        $this->comment('Paraît tout de suite.');
        self::assertSame(Comments::PUBLISHED, $this->stored()[0]['status']);
        self::assertStringContainsString('Paraît tout de suite.', $this->body($this->fragment()));
    }

    // Scénario 4 : texte brut, liens non cliquables, 2 000 caractères au plus

    public function testCommentIsKeptAsPlainTextWithoutClickableLinks(): void
    {
        $this->service(Comments::class)->setMode($this->service(Users::class)->current($this->makeUser(['redacteur_en_chef'])), 'apres');
        $this->signInReader($this->reader());
        $this->comment("<script>alert(1)</script> <b>gras</b>\n<a href=\"http://spam.test\">lien</a> http://spam.test\x07");

        self::assertSame("<script>alert(1)</script> <b>gras</b>\n<a href=\"http://spam.test\">lien</a> http://spam.test", $this->stored()[0]['body'], 'gardé tel quel, sans caractère de contrôle');
        $html = $this->body($this->fragment());
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;gras&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringNotContainsString('href="http://spam.test"', $html);
        self::assertStringNotContainsString('<b>gras', $html);
    }

    public function testCommentIsLimitedToTwoThousandCharacters(): void
    {
        $this->signInReader($this->reader());
        $this->comment(str_repeat('a', Comments::MAX + 1));
        self::assertSame([], $this->stored(), 'refusé, pas tronqué en silence');
        $fragment = $this->body($this->fragment());
        self::assertStringContainsString('dépasse 2 000 caractères', $fragment);
        self::assertStringContainsString(str_repeat('a', 50), $fragment, 'le texte est rendu au lecteur pour qu’il le raccourcisse');

        $this->comment(str_repeat('é', Comments::MAX), [], '+1 minute');
        self::assertCount(1, $this->stored(), '2 000 caractères, pas octets');
    }

    // Lecteurs connectés et vérifiés seulement

    public function testOnlySignedInVerifiedReadersComment(): void
    {
        $anonymous = $this->body($this->fragment());
        self::assertStringContainsString('href="/compte/connexion"', $anonymous);
        self::assertStringNotContainsString('<textarea', $anonymous);
        $this->submit('/commentaires/' . $this->article, ['body' => 'Anonyme', 't' => $this->service(Comments::class)->formToken()]);
        self::assertSame([], $this->stored());

        $this->signInReader($this->reader('nonverifie@exemple.test', verified: false));
        self::assertStringContainsString('href="/compte/verification"', $this->body($this->fragment()));
        $this->comment('Pas encore vérifié');
        self::assertSame([], $this->stored());

        $this->signInStaff($this->makeUser(['journaliste']));
        $this->comment('Compte de la rédaction');
        self::assertSame([], $this->stored(), 'un compte de la rédaction n’est pas un lecteur');
    }

    // Anti-robot : champ piège, délai minimal de saisie, limite par lecteur

    public function testRobotsAreTurnedAway(): void
    {
        $this->signInReader($this->reader());
        $this->comment('Piège rempli', ['site' => 'http://spam.test']);
        $this->comment('Trop rapide', [], '+1 second');
        $this->submit('/commentaires/' . $this->article, ['body' => 'Jeton forgé', 't' => time() . '.' . str_repeat('0', 64)]);
        self::assertSame([], $this->stored());

        $this->comment('Premier');
        $this->comment('Aussitôt après', [], '+10 seconds');
        self::assertCount(1, $this->stored(), '30 secondes entre deux commentaires');
        foreach (range(2, Comments::PER_HOUR + 1) as $i) {
            $this->comment("Commentaire $i", [], '+2 minutes');
        }
        self::assertCount(Comments::PER_HOUR, $this->stored(), 'au plus 5 par heure');
        $this->comment('Une heure plus tard', [], '+1 hour');
        self::assertCount(Comments::PER_HOUR + 1, $this->stored());
    }

    // Scénario 2 : masqué au seuil de signalements jusqu'à décision d'un modérateur

    public function testReportedCommentIsHiddenAtThresholdUntilAModeratorDecides(): void
    {
        $this->service(Comments::class)->setMode($this->service(Users::class)->current($this->makeUser(['redacteur_en_chef'])), 'apres');
        $this->signInReader($this->reader());
        $this->comment('Propos contestés');
        $id = (int) $this->stored()[0]['id'];

        $first = $this->reader('r1@exemple.test');
        $this->signInReader($first);
        self::assertStringContainsString('/commentaires/signalement/' . $id, $this->body($this->fragment()));
        $this->submit("/commentaires/signalement/$id", ['reason' => 'Insulte']);
        $this->submit("/commentaires/signalement/$id", ['reason' => 'Encore']);
        $this->signInReader($this->reader('r2@exemple.test'));
        $this->submit("/commentaires/signalement/$id");
        self::assertSame(Comments::PUBLISHED, $this->service(Comments::class)->find($id)['status'], 'deux lecteurs : pas encore le seuil');

        $this->signInReader($this->reader('r3@exemple.test'));
        $this->submit("/commentaires/signalement/$id");
        self::assertSame(Comments::HIDDEN, $this->service(Comments::class)->find($id)['status']);
        self::assertStringNotContainsString('Propos contestés', $this->body($this->fragment()));

        $this->signInStaff($this->moderator());
        $queue = $this->body($this->get('/redaction/commentaires?statut=masque'));
        self::assertStringContainsString('Propos contestés', $queue);
        self::assertStringContainsString('3 signalements', $queue);
        $this->submit("/redaction/commentaires/$id/publier", ['statut' => 'masque']);

        $this->signInReader($this->reader('r4@exemple.test'));
        $this->submit("/commentaires/signalement/$id");
        self::assertSame(Comments::PUBLISHED, $this->service(Comments::class)->find($id)['status'], 'les signalements tranchés ne comptent plus');
        self::assertStringContainsString('Propos contestés', $this->body($this->fragment()));
    }

    // Scénario 3 : le rédacteur en chef ferme les commentaires d'un article sensible

    public function testEditorInChiefClosesCommentsOnASensitiveArticle(): void
    {
        $this->signInStaff($this->makeUser(['secretaire_redaction']));
        self::assertSame(403, $this->submit('/redaction/commentaires/article/' . $this->article, ['open' => '0'])->getStatusCode());

        $this->signInStaff($this->makeUser(['redacteur_en_chef']));
        $this->submit('/redaction/commentaires/article/' . $this->article, ['open' => '0']);
        self::assertCount(1, $this->audit('commentaires.fermeture'));

        $this->signInReader($this->reader());
        $fragment = $this->body($this->fragment());
        self::assertStringContainsString('Les commentaires sont fermés', $fragment);
        self::assertStringNotContainsString('<textarea', $fragment);
        $this->submit('/commentaires/' . $this->article, ['body' => 'Fermé ?', 't' => $this->service(Comments::class)->formToken()]);
        self::assertSame([], $this->stored());
    }

    // Droits : modérateur, secrétariat, rédacteur en chef ; le DP consulte ; ni commercial ni administrateur

    public function testModerationRights(): void
    {
        $this->pdo->prepare("INSERT INTO comments (article_id, lang, body, status, created_at) VALUES (?, 'fr', 'À relire', 'en_attente', ?)")->execute([$this->article, $this->clock->stamp()]);
        $id = (int) $this->pdo->lastInsertId();

        foreach (['moderateur', 'secretaire_redaction', 'redacteur_en_chef', 'directeur_publication'] as $role) {
            $this->signInStaff($this->makeUser([$role]));
            $page = $this->get('/redaction/commentaires');
            self::assertSame(200, $page->getStatusCode(), $role);
            self::assertStringContainsString('À relire', $this->body($page));
            self::assertStringContainsString('href="/redaction/commentaires"', $this->body($page), "menu : $role");
        }
        self::assertSame(403, $this->submit("/redaction/commentaires/$id/publier")->getStatusCode(), 'le DP ne modère pas');

        foreach (['journaliste', 'commercial', 'administrateur'] as $role) {
            $this->signInStaff($this->makeUser([$role]));
            self::assertSame(403, $this->get('/redaction/commentaires')->getStatusCode(), $role);
            self::assertSame(403, $this->submit("/redaction/commentaires/$id/publier")->getStatusCode(), $role);
        }
        self::assertSame(Comments::PENDING, $this->service(Comments::class)->find($id)['status']);
    }

    // Données personnelles : un lecteur qui supprime son compte laisse des commentaires sans auteur

    public function testDeletedReaderLeavesAnonymousComments(): void
    {
        $this->service(Comments::class)->setMode($this->service(Users::class)->current($this->makeUser(['redacteur_en_chef'])), 'apres');
        $reader = $this->reader();
        $this->signInReader($reader);
        $this->comment('Je pars, mon avis reste.');
        $this->service(Readers::class)->delete($reader, self::PASSWORD);

        self::assertNull($this->stored()[0]['reader_id']);
        $this->signInReader(null);
        $fragment = $this->body($this->fragment());
        self::assertStringContainsString('Je pars, mon avis reste.', $fragment);
        self::assertStringContainsString('Ancien lecteur', $fragment);
    }
}
