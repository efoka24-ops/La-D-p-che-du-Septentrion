<?php

declare(strict_types=1);

namespace App\Newsroom\Sections;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Text\Slug;
use App\Newsroom\Articles\ArticleRefused;
use App\Public\ArticleUrls;
use App\Public\Redirects;
use PDO;

/**
 * Rubriques et sous-rubriques (FR-021, écran BO-Rubriques) : 2 niveaux au plus, un responsable,
 * l'ordre et la visibilité du menu. Renommer ou déplacer une rubrique redirige ses anciennes adresses.
 */
final class Sections
{
    /** Rubriques du lancement, dans l'ordre du menu (spec, US4). */
    public const LAUNCH = [
        ['Politique', 'Politics', []],
        ['Économie', 'Economy', [['Agriculture', 'Agriculture'], ['Entreprises', 'Business'], ['Finances publiques', 'Public finance'], ['Emploi', 'Jobs'], ['Innovation', 'Innovation']]],
        ['Société', 'Society', []],
        ['Régions', 'Regions', [['Grand Nord', 'Greater North']]],
        ['International', 'World', []],
        ['Sport', 'Sport', []],
        ['Culture', 'Culture', []],
        ['Tech', 'Tech', []],
        ['Opinions', 'Opinion', []],
    ];
    private const FIELDS = ['name_fr', 'name_en', 'slug_fr', 'slug_en', 'description_fr', 'description_en', 'parent_id', 'manager_user_id', 'visible'];

    /** @var list<callable(int): void> */
    private array $listeners = [];

    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit, private Redirects $redirects, private ArticleUrls $urls)
    {
    }

    /** Appelé après tout changement (le cache du menu et des pages se régénère). */
    public function onChange(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** Crée les rubriques du lancement qui manquent (installation). */
    public function seed(): int
    {
        $n = 0;
        foreach (self::LAUNCH as $order => [$fr, $en, $children]) {
            $parent = $this->findBySlug(Slug::make($fr), null);
            if ($parent === null) {
                $parent = $this->insert(['name_fr' => $fr, 'name_en' => $en, 'menu_order' => $order + 1]);
                $n++;
            }
            foreach ($children as $i => [$cfr, $cen]) {
                if ($this->findBySlug(Slug::make($cfr), $parent) === null) {
                    $this->insert(['name_fr' => $cfr, 'name_en' => $cen, 'parent_id' => $parent, 'menu_order' => $i + 1]);
                    $n++;
                }
            }
        }

        return $n;
    }

    /** @return list<array<string, mixed>> rubriques de premier niveau, avec « children » */
    public function tree(bool $visibleOnly = false): array
    {
        $rows = $this->pdo->query('SELECT s.*, u.name AS manager_name FROM sections s LEFT JOIN users u ON u.id = s.manager_user_id ORDER BY s.menu_order, s.id')->fetchAll();
        $top = [];
        foreach ($rows as $row) {
            if ($row['parent_id'] === null && (!$visibleOnly || $row['visible'])) {
                $top[(int) $row['id']] = $row + ['children' => []];
            }
        }
        foreach ($rows as $row) {
            if ($row['parent_id'] !== null && isset($top[(int) $row['parent_id']]) && (!$visibleOnly || $row['visible'])) {
                $top[(int) $row['parent_id']]['children'][] = $row;
            }
        }

        return array_values($top);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sections WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    public function url(int $id, string $lang): string
    {
        return $this->urls->sectionPath($id, $lang);
    }

    /** @param array<string, mixed> $data */
    public function create(CurrentUser $user, array $data): int
    {
        $this->authorise($user);
        $row = $this->clean($data, null);
        $row['menu_order'] = 1 + (int) $this->pdo->query('SELECT COALESCE(MAX(menu_order), 0) FROM sections WHERE parent_id ' . ($row['parent_id'] ? '= ' . (int) $row['parent_id'] : 'IS NULL'))->fetchColumn();
        $id = $this->insert($row);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'rubrique.creation', 'section', $id, array_keys(array_intersect_key($row, array_flip(self::FIELDS))));
        $this->emit($id);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(CurrentUser $user, int $id, array $data): void
    {
        $this->authorise($user);
        $current = $this->find($id) ?? throw ArticleRefused::invalid('Rubrique introuvable.');
        $row = $this->clean($data + $current, $id);
        $changed = array_keys(array_filter($row, fn ($v, $k) => (string) $v !== (string) ($current[$k] ?? ''), ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return;
        }
        $before = $this->urls->forSectionTree($id);
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", $changed));
        $this->pdo->prepare("UPDATE sections SET $sets WHERE id = ?")->execute([...array_map(fn ($k) => $row[$k], $changed), $id]);
        $this->redirects->track($before, $this->urls->forSectionTree($id));
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'rubrique.modification', 'section', $id, $changed);
        $this->emit($id);
    }

    /** @param list<int> $ids ordre voulu (rubriques sœurs) */
    public function reorder(CurrentUser $user, array $ids): void
    {
        $this->authorise($user);
        $stmt = $this->pdo->prepare('UPDATE sections SET menu_order = ? WHERE id = ?');
        foreach (array_values($ids) as $i => $id) {
            $stmt->execute([$i + 1, (int) $id]);
        }
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'rubrique.ordre', 'section', null, ['menu_order']);
        $this->emit(0);
    }

    /** @param array<string, mixed> $row */
    private function insert(array $row): int
    {
        $row += ['slug_fr' => Slug::make((string) $row['name_fr']), 'slug_en' => Slug::make((string) $row['name_en']), 'created_at' => $this->clock->stamp()];
        $cols = array_keys($row);
        $this->pdo->prepare('INSERT INTO sections (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));

        return (int) $this->pdo->lastInsertId();
    }

    private function findBySlug(string $slug, ?int $parent): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM sections WHERE slug_fr = ? AND ' . ($parent === null ? 'parent_id IS NULL' : 'parent_id = ?'));
        $stmt->execute($parent === null ? [$slug] : [$slug, $parent]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function clean(array $data, ?int $id): array
    {
        $row = [];
        foreach (['name_fr' => 120, 'name_en' => 120, 'description_fr' => 1000, 'description_en' => 1000] as $f => $max) {
            $row[$f] = mb_substr(trim(strip_tags((string) ($data[$f] ?? ''))), 0, $max);
        }
        if ($row['name_fr'] === '' || $row['name_en'] === '') {
            throw ArticleRefused::invalid('Le nom de la rubrique est exigé en français et en anglais.');
        }
        foreach (['fr', 'en'] as $lang) {
            $given = trim((string) ($data["slug_$lang"] ?? ''));
            $row["slug_$lang"] = Slug::make($given !== '' ? $given : $row["name_$lang"]);
            if ($row["slug_$lang"] === '') {
                throw ArticleRefused::invalid('Adresse de rubrique invalide.');
            }
        }
        $parent = (int) ($data['parent_id'] ?? 0) ?: null;
        if ($parent !== null) {
            $p = $this->find($parent) ?? throw ArticleRefused::invalid('Rubrique parente introuvable.');
            if ($p['parent_id'] !== null || $parent === $id) {
                throw ArticleRefused::invalid('Deux niveaux au plus : une sous-rubrique ne peut pas en contenir une autre.');
            }
            if ($id !== null && (int) $this->pdo->query('SELECT COUNT(*) FROM sections WHERE parent_id = ' . $id)->fetchColumn() > 0) {
                throw ArticleRefused::invalid('Cette rubrique a des sous-rubriques : elle reste au premier niveau.');
            }
        }
        $row['parent_id'] = $parent;
        foreach (['fr', 'en'] as $lang) {
            $stmt = $this->pdo->prepare("SELECT 1 FROM sections WHERE slug_$lang = ? AND " . ($parent === null ? 'parent_id IS NULL' : 'parent_id = ' . $parent) . ' AND id <> ?');
            $stmt->execute([$row["slug_$lang"], $id ?? 0]);
            if ($stmt->fetchColumn()) {
                throw ArticleRefused::invalid('Cette adresse de rubrique existe déjà à ce niveau : ' . $row["slug_$lang"] . '.');
            }
        }
        $row['manager_user_id'] = (int) ($data['manager_user_id'] ?? 0) ?: null;
        $row['visible'] = array_key_exists('visible', $data) ? (int) (bool) $data['visible'] : 1;

        return $row;
    }

    private function authorise(CurrentUser $user): void
    {
        if (!$user->can('sections.manage')) {
            throw ArticleRefused::forbidden('Seul le rédacteur en chef gère les rubriques.');
        }
    }

    private function emit(int $id): void
    {
        foreach ($this->listeners as $listener) {
            $listener($id);
        }
    }
}
