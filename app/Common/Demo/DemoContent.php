<?php

declare(strict_types=1);

namespace App\Common\Demo;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Briefs\Briefs;
use App\Newsroom\FrontPage;
use App\Newsroom\Media\MediaLibrary;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Workflow;
use PDO;

/**
 * Contenu de démonstration, avant le lancement, pour voir le rendu du site et s'exercer au
 * back-office. Tout est marqué « [Démo] » et se retire d'un coup (purge). Les articles passent par
 * le circuit normal (proposer, relire, valider) avec trois comptes de démonstration, suspendus à la fin
 * pour que l'installation invite le vrai rédacteur en chef.
 *
 * Étapes (une requête chacune, pour tenir dans la limite de temps de l'hébergeur) :
 * base → images:0 … images:3 → section:{slug} pour chaque rubrique → finish ; purge pour tout retirer.
 */
final class DemoContent
{
    public const MARK = '[Démo]';
    public const MARK_EN = '[Demo]';
    private const CREDIT = 'Démo';
    private const EMAIL = '@exemple.test';
    private const PALETTES = [
        [[246, 183, 110, 250, 226, 190], [176, 120, 64]], [[120, 170, 220, 214, 232, 246], [150, 140, 80]],
        [[236, 130, 90, 250, 210, 160], [140, 90, 50]], [[150, 190, 230, 230, 240, 250], [110, 140, 70]],
        [[245, 200, 150, 252, 236, 210], [190, 150, 90]], [[110, 150, 200, 200, 220, 240], [120, 110, 70]],
        [[250, 170, 120, 255, 220, 180], [160, 100, 60]], [[170, 200, 230, 235, 242, 250], [130, 150, 90]],
        [[230, 150, 100, 248, 205, 150], [120, 80, 45]], [[100, 140, 190, 190, 215, 238], [100, 120, 60]],
        [[248, 190, 130, 252, 232, 200], [200, 160, 100]], [[140, 175, 215, 220, 235, 248], [140, 130, 75]],
    ];

    public function __construct(
        private PDO $pdo,
        private Users $users,
        private Sections $sections,
        private MediaLibrary $media,
        private Articles $articles,
        private Workflow $workflow,
        private FrontPage $frontPage,
        private Briefs $briefs,
        private string $tmpDir,
    ) {
    }

    /** @return array<string, mixed> */
    public function run(string $step): array
    {
        if ($step === 'base') {
            return $this->base();
        }
        if (preg_match('/^images:(\d)$/', $step, $m)) {
            return $this->images((int) $m[1]);
        }
        if (preg_match('/^section:([a-z0-9-]+)$/', $step, $m)) {
            return $this->section($m[1]);
        }
        if ($step === 'finish') {
            return $this->finish();
        }
        if ($step === 'purge') {
            return $this->purge();
        }
        throw new \InvalidArgumentException('Étape inconnue.');
    }

    /** @return list<string> étapes dans l'ordre */
    public static function steps(): array
    {
        $steps = ['base', 'images:0', 'images:1', 'images:2', 'images:3'];
        foreach (array_keys(DemoTexts::TITLES) as $slug) {
            $steps[] = "section:$slug";
        }
        $steps[] = 'finish';

        return $steps;
    }

    /** @return array<string, mixed> */
    private function base(): array
    {
        $created = $this->sections->seed();
        $ids = [
            'rc' => $this->user('redacteur_en_chef', 'Rédaction démo (RC)', 1),
            'sr' => $this->user('secretaire_redaction', 'Secrétariat démo (SR)', 2),
            'jour' => $this->user('journaliste', 'Journaliste démo', 3),
        ];
        foreach ($this->pdo->query('SELECT id FROM sections')->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            $stmt = $this->pdo->prepare('SELECT 1 FROM user_sections WHERE user_id = ? AND section_id = ?');
            $stmt->execute([$ids['jour'], $sid]);
            if ($stmt->fetchColumn() === false) {
                $this->pdo->prepare('INSERT INTO user_sections (user_id, section_id) VALUES (?, ?)')->execute([$ids['jour'], $sid]);
            }
        }

        return ['sections_created' => $created, 'users' => $ids];
    }

    /** @return array<string, mixed> trois illustrations par appel (12 en tout) */
    private function images(int $part): array
    {
        $jour = $this->actor(3);
        $done = [];
        foreach (array_slice(self::PALETTES, $part * 3, 3, true) as $i => [$sky, $ground]) {
            $tmp = rtrim($this->tmpDir, '/') . "/demo-illu-$i.jpg";
            self::illustration($tmp, $sky, $ground, $i + 3);
            $done[] = $this->media->import($jour, $tmp, "demo-illu-$i.jpg", 'image/jpeg', [
                'alt_fr' => 'Illustration de démonstration : paysage du Sahel', 'alt_en' => 'Demo illustration: Sahel landscape',
                'caption_fr' => 'Illustration de démonstration', 'caption_en' => 'Demo illustration', 'credit' => self::CREDIT,
            ]);
            @unlink($tmp);
        }

        return ['media' => $done];
    }

    /** @return array<string, mixed> */
    private function section(string $slug): array
    {
        $list = DemoTexts::TITLES[$slug] ?? throw new \InvalidArgumentException('Rubrique inconnue.');
        $top = $this->sectionId($slug, null) ?? throw new \RuntimeException("Rubrique $slug absente : lancez l'étape base.");
        $existing = $this->pdo->prepare("SELECT COUNT(*) FROM articles a JOIN sections s ON s.id = a.section_id JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr' WHERE (s.id = ? OR s.parent_id = ?) AND t.title LIKE ?");
        $existing->execute([$top, $top, self::MARK . '%']);
        if ((int) $existing->fetchColumn() > 0) {
            return ['skipped' => $slug];
        }
        $children = $this->pdo->query('SELECT id, name_fr FROM sections WHERE parent_id = ' . $top . ' ORDER BY menu_order, id')->fetchAll();
        $photos = $this->photos();
        $jour = $this->actor(3);
        $sr = $this->actor(2);
        $rc = $this->actor(1);
        $ids = [];
        foreach ($list as $n => [$fr, $en, $kicker]) {
            $section = $children !== [] && $n % 2 === 1 ? (int) $children[intdiv($n, 2) % count($children)]['id'] : $top;
            $id = $this->articles->create($jour, $section);
            $photo = $photos === [] || ($slug === 'opinions' && $n % 3 !== 0) ? null : $photos[(crc32($slug) + $n) % count($photos)];
            foreach (['fr' => $fr, 'en' => $en] as $lang => $title) {
                $input = [
                    'title' => ($lang === 'fr' ? self::MARK : self::MARK_EN) . ' ' . $title,
                    'kicker' => $kicker,
                    'lede' => DemoTexts::lede($lang, $n),
                    'blocks' => DemoTexts::body($lang, $n),
                ];
                if ($photo !== null) {
                    $input['hero_media_id'] = $photo;
                }
                $this->articles->save($jour, $id, $lang, $input, false);
            }
            $this->articles->release($jour, $id);
            $this->workflow->propose($jour, $id);
            $this->workflow->startReview($sr, $id);
            $this->workflow->markReviewed($sr, $id, 'fr');
            $this->workflow->markReviewed($sr, $id, 'en');
            $this->workflow->validateAndPublish($rc, $id);
            $ids[] = $id;
        }

        return ['section' => $slug, 'articles' => $ids];
    }

    /** @return array<string, mixed> une, brèves, plus lus, dates étalées, comptes suspendus */
    private function finish(): array
    {
        $ids = $this->demoArticleIds();
        // Dates de publication étalées sur trois jours, la plus récente d'abord
        rsort($ids);
        $now = time();
        foreach ($ids as $k => $id) {
            $at = gmdate('Y-m-d H:i:s', $now - $k * 2400 - 300);
            $this->pdo->prepare('UPDATE articles SET published_at = ?, first_published_at = ? WHERE id = ?')->execute([$at, $at, $id]);
        }

        $rc = $this->actor(1);
        $sr = $this->actor(2);
        $withPhoto = $this->pdo->query("SELECT a.id FROM articles a JOIN sections s ON s.id = a.section_id LEFT JOIN sections p ON p.id = s.parent_id
            WHERE a.hero_media_id IS NOT NULL AND COALESCE(p.slug_fr, s.slug_fr) <> 'opinions' AND a.id IN (" . implode(',', $ids ?: [0]) . ')
            ORDER BY a.first_published_at DESC')->fetchAll(PDO::FETCH_COLUMN);
        $front = [];
        $seen = [];
        foreach ($withPhoto as $id) { // une : des rubriques différentes
            $sec = (int) $this->pdo->query('SELECT section_id FROM articles WHERE id = ' . (int) $id)->fetchColumn();
            if (!isset($seen[$sec])) {
                $seen[$sec] = true;
                $front[] = ['article_id' => (int) $id];
            }
            if (count($front) === 6) {
                break;
            }
        }
        $this->frontPage->compose($rc, $front);

        $regions = $this->sectionId('regions', null);
        $briefs = 0;
        foreach (DemoTexts::BRIEFS as [$fr, $en]) {
            $b = $this->briefs->create($sr, ['text_fr' => self::MARK . ' ' . $fr, 'text_en' => self::MARK_EN . ' ' . $en, 'source' => self::CREDIT, 'section_id' => $regions]);
            $this->briefs->publish($sr, $b);
            $briefs++;
        }

        $this->pdo->exec('DELETE FROM most_read');
        $stamp = gmdate('Y-m-d H:i:s');
        $popular = $ids;
        shuffle($popular);
        foreach (array_slice($popular, 0, 10) as $pos => $id) {
            $this->pdo->prepare('INSERT INTO most_read (position, article_id, views, computed_at) VALUES (?, ?, ?, ?)')->execute([$pos + 1, $id, 900 - $pos * 70, $stamp]);
        }

        $this->pdo->exec("UPDATE users SET status = 'suspended' WHERE email LIKE 'demo-%" . self::EMAIL . "'");

        return ['articles' => count($ids), 'front_page' => count($front), 'briefs' => $briefs];
    }

    /** @return array<string, mixed> retire articles et brèves de démonstration (les illustrations restent dans la médiathèque) */
    private function purge(): array
    {
        $ids = $this->demoArticleIds();
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($ids !== []) {
            $in = implode(',', $ids);
            $translations = implode(',', $this->pdo->query("SELECT id FROM article_translations WHERE article_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN) ?: [0]);
            $mysql && $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            try {
                foreach ($this->tablesWith('translation_id') as $table) {
                    $this->pdo->exec("DELETE FROM $table WHERE translation_id IN ($translations)");
                }
                foreach ($this->tablesWith('article_id') as $table) {
                    $this->pdo->exec("DELETE FROM $table WHERE article_id IN ($in)");
                }
                $this->pdo->exec("DELETE FROM articles WHERE id IN ($in)");
            } finally {
                $mysql && $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
        $briefs = $this->pdo->prepare('SELECT id FROM briefs WHERE text_fr LIKE ?');
        $briefs->execute([self::MARK . '%']);
        $briefIds = $briefs->fetchAll(PDO::FETCH_COLUMN);
        if ($briefIds !== []) {
            $in = implode(',', array_map('intval', $briefIds));
            $mysql && $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            try {
                foreach ($this->tablesWith('brief_id') as $table) {
                    $this->pdo->exec("DELETE FROM $table WHERE brief_id IN ($in)");
                }
                $this->pdo->exec("DELETE FROM briefs WHERE id IN ($in)");
            } finally {
                $mysql && $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }

        return ['articles_removed' => count($ids), 'briefs_removed' => count($briefIds)];
    }

    /** @return list<int> */
    private function demoArticleIds(): array
    {
        $stmt = $this->pdo->prepare("SELECT DISTINCT article_id FROM article_translations WHERE lang = 'fr' AND title LIKE ?");
        $stmt->execute([self::MARK . '%']);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> tables (hors articles) qui ont la colonne donnée */
    private function tablesWith(string $column): array
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $stmt = $this->pdo->prepare('SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = ?');
            $stmt->execute([$column]);

            return array_values(array_diff($stmt->fetchAll(PDO::FETCH_COLUMN), ['articles', 'briefs']));
        }
        $tables = [];
        foreach ($this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            foreach ($this->pdo->query("PRAGMA table_info($t)")->fetchAll() as $col) {
                if ($col['name'] === $column && !in_array($t, ['articles', 'briefs'], true)) {
                    $tables[] = $t;
                }
            }
        }

        return $tables;
    }

    private function user(string $role, string $name, int $n): int
    {
        $email = "demo-$n" . self::EMAIL;
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $now = gmdate('Y-m-d H:i:s');
        if (($id = $stmt->fetchColumn()) !== false) {
            $this->pdo->prepare("UPDATE users SET status = 'active', updated_at = ? WHERE id = ?")->execute([$now, $id]);

            return (int) $id;
        }
        // Mot de passe aléatoire jamais communiqué : ces comptes ne servent qu'au circuit de publication
        $this->pdo->prepare('INSERT INTO users (name, email, phone, password_hash, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$name, $email, '+2376900000' . str_pad((string) $n, 2, '0', STR_PAD_LEFT), password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'active', $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_roles (user_id, role_id, granted_at) SELECT ?, id, ? FROM roles WHERE code = ?')->execute([$id, $now, $role]);

        return $id;
    }

    private function actor(int $n): CurrentUser
    {
        $stmt = $this->pdo->prepare("SELECT id FROM users WHERE email = ? AND status = 'active'");
        $stmt->execute(["demo-$n" . self::EMAIL]);
        $id = $stmt->fetchColumn();

        return ($id === false ? null : $this->users->current((int) $id)) ?? throw new \RuntimeException("Compte de démonstration $n absent ou suspendu : lancez l'étape base.");
    }

    private function sectionId(string $slug, ?int $parent): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM sections WHERE slug_fr = ? AND ' . ($parent === null ? 'parent_id IS NULL' : 'parent_id = ' . $parent));
        $stmt->execute([$slug]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @return list<int> */
    private function photos(): array
    {
        $stmt = $this->pdo->prepare("SELECT id FROM media WHERE kind = 'image' AND credit = ? ORDER BY id");
        $stmt->execute([self::CREDIT]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Paysage du Sahel dessiné (pas de photo réelle).
     *
     * @param array{int,int,int,int,int,int} $sky dégradé haut → bas
     * @param array{int,int,int} $ground
     */
    public static function illustration(string $file, array $sky, array $ground, int $seed): void
    {
        mt_srand($seed);
        $w = 1600;
        $h = 1000;
        $im = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) {
            $t = $y / $h;
            imageline($im, 0, $y, $w, $y, (int) imagecolorallocate($im, (int) ($sky[0] + ($sky[3] - $sky[0]) * $t), (int) ($sky[1] + ($sky[4] - $sky[1]) * $t), (int) ($sky[2] + ($sky[5] - $sky[2]) * $t)));
        }
        imagefilledellipse($im, mt_rand(300, 1300), mt_rand(180, 360), 180, 180, (int) imagecolorallocatealpha($im, 255, 236, 190, 30));
        foreach ([0.62, 0.72, 0.84] as $i => $level) {
            $pts = [0, $h];
            for ($x = 0; $x <= $w; $x += 40) {
                $pts[] = $x;
                $pts[] = (int) ($h * $level + sin($x / (180 + 60 * $i) + $seed) * 40 + mt_rand(-10, 10));
            }
            $pts[] = $w;
            $pts[] = $h;
            $k = 1 - $i * 0.18;
            imagefilledpolygon($im, $pts, (int) imagecolorallocate($im, (int) ($ground[0] * $k), (int) ($ground[1] * $k), (int) ($ground[2] * $k)));
        }
        $dark = (int) imagecolorallocate($im, 52, 44, 30);
        imagesetthickness($im, 10);
        for ($t = 0; $t < 7; $t++) { // acacias
            $x = mt_rand(80, $w - 80);
            $y = (int) ($h * 0.74 + mt_rand(-20, 60));
            imageline($im, $x, $y, $x + mt_rand(-10, 10), $y - 120, $dark);
            imagefilledellipse($im, $x, $y - 130, mt_rand(170, 240), 60, $dark);
        }
        imagejpeg($im, $file, 82);
        imagedestroy($im);
    }
}
