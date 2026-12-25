<?php

declare(strict_types=1);

namespace App\Ads;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Time;
use App\Newsroom\Media\ImageProcessor;
use PDO;

/**
 * Emplacements et campagnes (T064, FR-013), séparés de la rédaction et gérés par le commercial.
 * Les campagnes en cours sont écrites dans un fichier statique (actives.json) que le site lit
 * après le texte : aucune requête PHP ni base de données par affichage.
 */
final class Campaigns
{
    public const MAX_BYTES = 300 * 1024;
    public const LANGS = ['tous' => 'Les deux langues', 'fr' => 'Français', 'en' => 'Anglais'];
    public const STATUSES = ['active' => 'Active', 'suspendue' => 'Suspendue'];
    private const RATIO_TOLERANCE = 0.03;
    private const LOOKAHEAD = 86400; // les campagnes du lendemain partent à l'heure même si le cron tarde

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private AuditLog $audit,
        private ImageProcessor $images,
        private string $dir,
        private string $url = '/pub',
    ) {
        $this->url = rtrim($url, '/');
    }

    /** @return list<array<string, mixed>> */
    public function slots(): array
    {
        return $this->pdo->query('SELECT * FROM ad_slots ORDER BY id')->fetchAll();
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function create(CurrentUser $user, array $fields, string $image): int
    {
        $this->guard($user);
        $data = $this->validate($fields);
        $data += $this->storeImage($image, $data['slot']);
        $now = $this->clock->stamp();
        $this->pdo->prepare(
            'INSERT INTO campaigns (slot_id, advertiser, name, image_path, image_width, image_height, link_url, alt_fr, alt_en, lang, starts_at, ends_at, weight, status, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $data['slot']['id'], $data['advertiser'], $data['name'], $data['image_path'], $data['image_width'], $data['image_height'], $data['link_url'],
            $data['alt_fr'], $data['alt_en'], $data['lang'], $data['starts_at'], $data['ends_at'], $data['weight'], 'active', $user->id, $now, $now,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::ABONNEMENT, 'publicite.creation', 'campaign', $id);
        $this->publishActive();

        return $id;
    }

    /** @param array<string, mixed> $fields */
    public function update(CurrentUser $user, int $id, array $fields, ?string $image = null): void
    {
        $this->guard($user);
        $current = $this->find($id) ?? throw AdRefused::invalid('Campagne introuvable.');
        $data = $this->validate($fields);
        if ($image !== null) {
            $data += $this->storeImage($image, $data['slot']);
        } elseif ((int) $data['slot']['id'] !== (int) $current['slot_id']) {
            $this->checkFormat((int) $current['image_width'], (int) $current['image_height'], $data['slot']);
        }
        $columns = ['slot_id' => $data['slot']['id']] + array_intersect_key($data, array_flip(['advertiser', 'name', 'link_url', 'alt_fr', 'alt_en', 'lang', 'starts_at', 'ends_at', 'weight', 'image_path', 'image_width', 'image_height']));
        $changed = [];
        foreach ($columns as $column => $value) {
            if ((string) $current[$column] !== (string) $value) {
                $changed[] = $column;
            }
        }
        if ($changed === []) {
            return;
        }
        $sets = implode(', ', array_map(fn ($c) => "$c = ?", $changed));
        $this->pdo->prepare("UPDATE campaigns SET $sets, updated_at = ? WHERE id = ?")
            ->execute([...array_map(fn ($c) => $columns[$c], $changed), $this->clock->stamp(), $id]);
        $this->audit->record($user->id, AuditLog::ABONNEMENT, 'publicite.modification', 'campaign', $id, $changed);
        $this->publishActive();
    }

    public function setStatus(CurrentUser $user, int $id, string $status): void
    {
        $this->guard($user);
        if (!isset(self::STATUSES[$status])) {
            throw AdRefused::invalid('Statut inconnu.');
        }
        $this->find($id) ?? throw AdRefused::invalid('Campagne introuvable.');
        $this->pdo->prepare('UPDATE campaigns SET status = ?, updated_at = ? WHERE id = ?')->execute([$status, $this->clock->stamp(), $id]);
        $this->audit->record($user->id, AuditLog::ABONNEMENT, 'publicite.statut', 'campaign', $id, ['status']);
        $this->publishActive();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT c.*, s.code AS slot, s.name AS slot_name, s.width AS slot_width, s.height AS slot_height FROM campaigns c JOIN ad_slots s ON s.id = c.slot_id WHERE c.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row ? $this->decorate($row) : null;
    }

    /** @return list<array<string, mixed>> les plus récentes d'abord */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT c.*, s.code AS slot, s.name AS slot_name, s.width AS slot_width, s.height AS slot_height FROM campaigns c JOIN ad_slots s ON s.id = c.slot_id ORDER BY c.starts_at DESC, c.id DESC')->fetchAll();

        return array_map(fn ($r) => $this->decorate($r), $rows);
    }

    /** Réécrit actives.json : campagnes actives, non échues, commençant dans les 24 h. */
    public function publishActive(): int
    {
        $now = $this->clock->now();
        $stmt = $this->pdo->prepare(
            "SELECT c.*, s.code AS slot FROM campaigns c JOIN ad_slots s ON s.id = c.slot_id
             WHERE c.status = 'active' AND c.ends_at >= ? AND c.starts_at <= ? ORDER BY c.id"
        );
        $stmt->execute([$this->clock->stamp($now), $this->clock->stamp($now->modify('+' . self::LOOKAHEAD . ' seconds'))]);
        $campaigns = array_map(fn (array $c) => [
            'id' => (int) $c['id'],
            'slot' => (string) $c['slot'],
            'lang' => (string) $c['lang'],
            'from' => (int) strtotime($c['starts_at'] . ' UTC'),
            'until' => (int) strtotime($c['ends_at'] . ' UTC'),
            'weight' => (int) $c['weight'],
            'img' => $this->url . '/' . $c['image_path'],
            'w' => (int) $c['image_width'],
            'h' => (int) $c['image_height'],
            'href' => (string) $c['link_url'],
            'alt' => ['fr' => (string) $c['alt_fr'], 'en' => (string) $c['alt_en']],
        ], $stmt->fetchAll());

        $this->ensureDir();
        $json = json_encode(['generated' => $now->format('c'), 'campaigns' => $campaigns], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $tmp = $this->dir . '/actives.json.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $json);
        rename($tmp, $this->dir . '/actives.json');

        return count($campaigns);
    }

    private function guard(CurrentUser $user): void
    {
        if (!$user->can('monetisation.manage')) {
            throw AdRefused::forbidden();
        }
    }

    /**
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    private function validate(array $f): array
    {
        $text = fn (string $key, int $max) => mb_substr(trim(strip_tags((string) ($f[$key] ?? ''))), 0, $max);
        $data = [
            'advertiser' => $text('advertiser', 120),
            'name' => $text('name', 120),
            'alt_fr' => $text('alt_fr', 160),
            'alt_en' => $text('alt_en', 160),
            'link_url' => trim((string) ($f['link_url'] ?? '')),
            'lang' => (string) ($f['lang'] ?? 'tous'),
            'weight' => (int) ($f['weight'] ?? 1),
        ];
        foreach (['advertiser' => 'l’annonceur', 'name' => 'le nom de la campagne', 'alt_fr' => 'le texte alternatif en français', 'alt_en' => 'le texte alternatif en anglais'] as $key => $label) {
            if ($data[$key] === '') {
                throw AdRefused::invalid("Indiquez $label.");
            }
        }
        $scheme = strtolower((string) parse_url($data['link_url'], PHP_URL_SCHEME));
        if (strlen($data['link_url']) > 500 || !in_array($scheme, ['http', 'https'], true) || filter_var($data['link_url'], FILTER_VALIDATE_URL) === false) {
            throw AdRefused::invalid('Le lien doit être une adresse web complète (https://…).');
        }
        if (!isset(self::LANGS[$data['lang']])) {
            throw AdRefused::invalid('Langue inconnue.');
        }
        if ($data['weight'] < 1 || $data['weight'] > 10) {
            throw AdRefused::invalid('Le poids va de 1 à 10.');
        }
        $start = $this->date((string) ($f['starts_on'] ?? ''));
        $end = $this->date((string) ($f['ends_on'] ?? ''));
        if ($start === null || $end === null) {
            throw AdRefused::invalid('Indiquez les dates de début et de fin.');
        }
        if ($end < $start) {
            throw AdRefused::invalid('La fin doit suivre le début.');
        }
        $data['starts_at'] = (string) Time::toUtc("$start 00:00:00");
        $data['ends_at'] = (string) Time::toUtc("$end 23:59:59");

        $stmt = $this->pdo->prepare('SELECT * FROM ad_slots WHERE code = ?');
        $stmt->execute([(string) ($f['slot'] ?? '')]);
        $data['slot'] = $stmt->fetch() ?: throw AdRefused::invalid('Emplacement inconnu.');

        return $data;
    }

    private function date(string $value): ?string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d && $d->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * @param array<string, mixed> $slot
     * @return array{image_path: string, image_width: int, image_height: int}
     */
    private function storeImage(string $path, array $slot): array
    {
        $bytes = (int) @filesize($path);
        if ($bytes === 0) {
            throw AdRefused::invalid('Choisissez le visuel de la campagne.');
        }
        if ($bytes > self::MAX_BYTES) {
            throw AdRefused::invalid('Le visuel dépasse 300 Ko : allégez-le pour les connexions 3G.');
        }
        $mime = $this->images->detect($path) ?? throw AdRefused::invalid('Formats acceptés : JPG, PNG ou WebP.');
        [$w, $h] = $this->images->size($path);
        $this->checkFormat($w, $h, $slot);
        $name = substr((string) sha1_file($path), 0, 20) . '.' . ImageProcessor::MIMES[$mime];
        $this->ensureDir();
        if (!is_file($this->dir . '/' . $name) && !copy($path, $this->dir . '/' . $name)) {
            throw new \RuntimeException('Visuel impossible à enregistrer');
        }

        return ['image_path' => $name, 'image_width' => $w, 'image_height' => $h];
    }

    /** @param array<string, mixed> $slot */
    private function checkFormat(int $w, int $h, array $slot): void
    {
        $sw = (int) $slot['width'];
        $sh = (int) $slot['height'];
        if ($h === 0 || abs(($w / $h) - ($sw / $sh)) / ($sw / $sh) > self::RATIO_TOLERANCE) {
            throw AdRefused::invalid("Le visuel doit avoir les proportions de l’emplacement {$slot['name']} ({$sw} × {$sh}).");
        }
        if ($w < $sw) {
            throw AdRefused::invalid("Le visuel doit faire au moins {$sw} × {$sh} pixels.");
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decorate(array $row): array
    {
        $now = $this->clock->stamp();
        $state = $row['status'] === 'suspendue' ? 'Suspendue' : ($row['ends_at'] < $now ? 'Terminée' : ($row['starts_at'] > $now ? 'Programmée' : 'En cours'));

        return $row + [
            'starts_on' => Time::local($row['starts_at'], 'Y-m-d'),
            'ends_on' => Time::local($row['ends_at'], 'Y-m-d'),
            'starts_local' => Time::local($row['starts_at'], 'd/m/Y'),
            'ends_local' => Time::local($row['ends_at'], 'd/m/Y'),
            'image_url' => $this->url . '/' . $row['image_path'],
            'state' => $state,
        ];
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0775, true);
        }
    }
}
