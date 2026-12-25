<?php

declare(strict_types=1);

namespace App\Newsroom\Live;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Cache\PageCache;
use App\Common\Clock;
use App\Common\Time;
use App\Newsroom\Blocks\HtmlCleaner;
use PDO;

/**
 * Direct et dernière minute (US14, FR-014). Chaque changement réécrit un fichier JSON statique
 * ({dir}/{id}.json et {dir}/bandeau.json) que site.js relit toutes les 15 s : la page du direct et
 * le bandeau des pages en cache se mettent à jour sans appeler PHP (constitution IV).
 *
 * live.manage : ouvrir et clore (secrétariat, rédacteur en chef) ; live.write : entrées, corrections,
 * épinglage (journaliste, secrétariat, rédacteur en chef) ; bandeau : rédacteur en chef seul.
 */
final class Lives
{
    public const REFRESH_SECONDS = 15;
    public const MAX_TEXT = 2000;
    public const MAX_TITLE = 200;
    private const JSON_ENTRIES = 200;

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private AuditLog $audit,
        private HtmlCleaner $cleaner,
        private string $dir,
        private ?PageCache $cache = null,
    ) {
        $this->dir = rtrim($dir, '/\\');
    }

    /** Adresse publique d'un direct. */
    public static function url(int $id, string $lang): string
    {
        return $lang === 'en' ? "/en/live/$id" : "/direct/$id";
    }

    /** @param array<string, mixed> $data */
    public function open(CurrentUser $user, array $data): int
    {
        $this->require($user, 'live.manage', 'Seuls le secrétariat de rédaction et le rédacteur en chef ouvrent un direct.');
        $title = $this->titles($data);
        $now = $this->clock->stamp();
        $this->pdo->prepare(
            'INSERT INTO lives (title_fr, title_en, section_id, article_id, status, banner, opened_by, opened_at, updated_at) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)'
        )->execute([$title['fr'], $title['en'], $this->optionalId($data['section_id'] ?? null), $this->optionalId($data['article_id'] ?? null), 'ouvert', $user->id, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'direct.ouverture', 'direct', $id, ['title_fr', 'title_en']);
        $this->publish($id);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function addEntry(CurrentUser $user, int $liveId, array $data): int
    {
        $this->require($user, 'live.write', 'Vous ne pouvez pas écrire dans un direct.');
        $live = $this->openOnly($liveId);
        $text = $this->texts($data);
        $now = $this->clock->stamp();
        $this->pdo->prepare('INSERT INTO live_entries (live_id, text_fr, text_en, posted_at, author_id, pinned) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$live['id'], $text['fr'], $text['en'], $now, $user->id, empty($data['pinned']) ? 0 : 1]);
        $id = (int) $this->pdo->lastInsertId();
        $this->touch($liveId);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'direct.entree', 'direct', $liveId, ['text_fr', 'text_en']);
        $this->publish($liveId);

        return $id;
    }

    /** Correction d'une entrée publiée : le texte change et la mention « corrigé à » s'affiche. @param array<string, mixed> $data */
    public function correctEntry(CurrentUser $user, int $entryId, array $data): void
    {
        $this->require($user, 'live.write', 'Vous ne pouvez pas corriger une entrée de direct.');
        $entry = $this->entry($entryId);
        $this->openOnly((int) $entry['live_id']);
        $text = $this->texts($data);
        $this->pdo->prepare('UPDATE live_entries SET text_fr = ?, text_en = ?, corrected_at = ? WHERE id = ?')
            ->execute([$text['fr'], $text['en'], $this->clock->stamp(), $entryId]);
        $this->touch((int) $entry['live_id']);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'direct.correction', 'direct', (int) $entry['live_id'], ['text_fr', 'text_en']);
        $this->publish((int) $entry['live_id']);
    }

    public function pin(CurrentUser $user, int $entryId, bool $pinned): void
    {
        $this->require($user, 'live.write', 'Vous ne pouvez pas épingler une entrée de direct.');
        $entry = $this->entry($entryId);
        $this->openOnly((int) $entry['live_id']);
        $this->pdo->prepare('UPDATE live_entries SET pinned = ? WHERE id = ?')->execute([$pinned ? 1 : 0, $entryId]);
        $this->touch((int) $entry['live_id']);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'direct.epingle', 'direct', (int) $entry['live_id'], ['pinned']);
        $this->publish((int) $entry['live_id']);
    }

    /** Fermer le direct retire aussi le bandeau (US14, scénario 2). */
    public function close(CurrentUser $user, int $liveId): void
    {
        $this->require($user, 'live.manage', 'Seuls le secrétariat de rédaction et le rédacteur en chef closent un direct.');
        $this->openOnly($liveId);
        $now = $this->clock->stamp();
        $this->pdo->prepare("UPDATE lives SET status = 'clos', banner = 0, closed_at = ?, updated_at = ? WHERE id = ?")->execute([$now, $now, $liveId]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'direct.cloture', 'direct', $liveId, ['status']);
        $this->publish($liveId);
    }

    /** Bandeau « En direct » sur toutes les pages : rédacteur en chef seul, un seul direct à la fois. */
    public function setBanner(CurrentUser $user, int $liveId, bool $active): void
    {
        $this->require($user, 'editorial.publish', 'Seul le rédacteur en chef active ou retire le bandeau direct.');
        if ($active) {
            $this->openOnly($liveId); // pas de bandeau sur un direct clos
        } elseif ($this->find($liveId) === null) {
            throw LiveRefused::notFound();
        }
        $now = $this->clock->stamp();
        if ($active) {
            $this->pdo->prepare('UPDATE lives SET banner = 0, updated_at = ? WHERE banner = 1 AND id <> ?')->execute([$now, $liveId]);
        }
        $this->pdo->prepare('UPDATE lives SET banner = ?, updated_at = ? WHERE id = ?')->execute([$active ? 1 : 0, $now, $liveId]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'direct.bandeau', 'direct', $liveId, ['banner']);
        $this->publish($liveId);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM lives WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return list<array<string, mixed>> les plus récents d'abord */
    public function all(int $limit = 50): array
    {
        return $this->pdo->query("SELECT * FROM lives ORDER BY status = 'ouvert' DESC, opened_at DESC, id DESC LIMIT " . max(1, $limit))->fetchAll();
    }

    /** Entrées affichées : épinglées d'abord, puis les plus récentes. @return list<array<string, mixed>> */
    public function entries(int $liveId, int $limit = self::JSON_ENTRIES): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM live_entries WHERE live_id = ? ORDER BY pinned DESC, posted_at DESC, id DESC LIMIT ' . max(1, $limit));
        $stmt->execute([$liveId]);

        return $stmt->fetchAll();
    }

    /** Données publiques d'un direct, identiques dans le fichier JSON et dans la page. @return array<string, mixed> */
    public function view(int $liveId): array
    {
        $live = $this->find($liveId) ?? throw LiveRefused::notFound();

        return [
            'id' => (int) $live['id'],
            'status' => (string) $live['status'],
            'title' => ['fr' => (string) $live['title_fr'], 'en' => (string) $live['title_en']],
            'url' => ['fr' => self::url($liveId, 'fr'), 'en' => self::url($liveId, 'en')],
            'opened' => self::iso($live['opened_at']),
            'closed' => self::iso($live['closed_at']),
            'updated' => self::iso($live['updated_at']),
            'refresh' => self::REFRESH_SECONDS,
            'entries' => array_map(fn (array $e) => [
                'id' => (int) $e['id'],
                'at' => self::iso($e['posted_at']),
                'time' => Time::local($e['posted_at'], 'H:i'),
                'text' => ['fr' => (string) $e['text_fr'], 'en' => (string) $e['text_en']],
                'pinned' => (bool) $e['pinned'],
                'corrected' => $e['corrected_at'] ? Time::local($e['corrected_at'], 'H:i') : null,
            ], $this->entries($liveId)),
        ];
    }

    /** Réécrit le fichier du direct et celui du bandeau ; oublie la page en cache (lecture sans JavaScript). */
    public function publish(int $liveId): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("Dossier du direct impossible à créer : {$this->dir}");
        }
        $this->write("$liveId.json", $this->view($liveId));
        $banner = $this->pdo->query("SELECT * FROM lives WHERE banner = 1 AND status = 'ouvert' ORDER BY updated_at DESC LIMIT 1")->fetch();
        $this->write('bandeau.json', $banner ? [
            'active' => true,
            'id' => (int) $banner['id'],
            'title' => ['fr' => (string) $banner['title_fr'], 'en' => (string) $banner['title_en']],
            'url' => ['fr' => self::url((int) $banner['id'], 'fr'), 'en' => self::url((int) $banner['id'], 'en')],
            'updated' => self::iso($banner['updated_at']),
        ] : ['active' => false, 'updated' => self::iso($this->clock->stamp())]);
        $this->cache?->forget([self::url($liveId, 'fr'), self::url($liveId, 'en')]);
    }

    public static function iso(?string $utc): ?string
    {
        return $utc ? gmdate('c', (int) strtotime($utc . ' UTC')) : null;
    }

    /** @param array<string, mixed> $data */
    private function write(string $name, array $data): void
    {
        $file = $this->dir . '/' . $name;
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        rename($tmp, $file); // remplacement atomique : site.js ne lit jamais un fichier à moitié écrit
    }

    /** @param array<string, mixed> $data @return array{fr: string, en: string} */
    private function titles(array $data): array
    {
        $out = [];
        foreach (['fr', 'en'] as $lang) {
            $title = $this->cleaner->text((string) ($data["title_$lang"] ?? ''));
            if ($title === '') {
                throw LiveRefused::invalid('Le titre du direct est obligatoire en français et en anglais.');
            }
            $out[$lang] = mb_substr($title, 0, self::MAX_TITLE);
        }

        return $out;
    }

    /** Texte brut dans les deux langues, paragraphes gardés. @param array<string, mixed> $data @return array{fr: string, en: string} */
    private function texts(array $data): array
    {
        $out = [];
        foreach (['fr', 'en'] as $lang) {
            $raw = (string) ($data["text_$lang"] ?? '');
            if (mb_strlen($raw) > self::MAX_TEXT) {
                throw LiveRefused::invalid('Une entrée de direct fait ' . self::MAX_TEXT . ' caractères au plus par langue.');
            }
            $lines = array_filter(array_map(fn ($l) => $this->cleaner->text($l), preg_split('/\R/u', $raw) ?: []), fn ($l) => $l !== '');
            $text = implode("\n", $lines);
            if ($text === '') {
                throw LiveRefused::invalid('Une entrée de direct paraît en français et en anglais : remplissez les deux langues.');
            }
            $out[$lang] = $text;
        }

        return $out;
    }

    private function require(CurrentUser $user, string $permission, string $message): void
    {
        if (!$user->can($permission)) {
            throw LiveRefused::forbidden($message);
        }
    }

    /** @return array<string, mixed> */
    private function openOnly(int $liveId): array
    {
        $live = $this->find($liveId) ?? throw LiveRefused::notFound();
        if ($live['status'] !== 'ouvert') {
            throw LiveRefused::conflict('Ce direct est clos.');
        }

        return $live;
    }

    /** @return array<string, mixed> */
    private function entry(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM live_entries WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: throw LiveRefused::notFound();
    }

    private function touch(int $liveId): void
    {
        $this->pdo->prepare('UPDATE lives SET updated_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $liveId]);
    }

    private function optionalId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
