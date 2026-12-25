<?php

declare(strict_types=1);

namespace App\Newsroom;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Rbac\SectionAccess;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Articles\Status;
use PDO;

/**
 * Circuit de validation des articles (T029, contracts/workflow.md).
 * Seul le rédacteur en chef programme et publie ; le directeur de la publication ne fait que dépublier.
 * Toute transition refusée est journalisée. Chaque transition acceptée écrit un workflow_events.
 */
final class Workflow
{
    public const TRASH_DAYS = 30;
    public const MIN_REASON = 5;

    /** @var array<string, list<callable>> */
    private array $listeners = [];
    /** @var list<callable(array<string, mixed>, array<string, array<string, mixed>>): list<string>> */
    private array $checks = [];

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private Articles $articles,
        private AuditLog $audit,
        private SectionAccess $sections,
    ) {
    }

    /** Événements : published, unpublished, corrected, scheduled, moved (le cache et le plan de site s'y abonnent). */
    public function on(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    /** Contrôle supplémentaire avant validation (médias complets, US5). */
    public function addCheck(callable $check): void
    {
        $this->checks[] = $check;
    }

    // ---------- Transitions ----------

    public function propose(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'propose', $user->can('editorial.write') && $this->articles->canEdit($user, $article));
        $this->move($user, $article, [Status::BROUILLON], Status::PROPOSE, 'proposition', ['proposed_at' => $this->clock->stamp(), 'return_reason' => null]);
    }

    public function startReview(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'relecture', $user->can('editorial.review'));
        $this->move($user, $article, [Status::PROPOSE], Status::RELECTURE, 'relecture');
    }

    public function sendBack(CurrentUser $user, int $id, string $reason): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'renvoi', $user->can('editorial.review'));
        $reason = $this->reason($user, $article, $reason, 'Le renvoi exige un motif, visible de l’auteur.');
        $this->move($user, $article, [Status::RELECTURE], Status::BROUILLON, 'renvoi', ['return_reason' => $reason], $reason);
    }

    public function validate(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'validation', $user->can('editorial.review'));
        $this->ready($user, $article);
        $this->move($user, $article, [Status::RELECTURE], Status::VALIDE, 'validation');
    }

    /** « Valider et publier » du rédacteur en chef : deux entrées distinctes au journal du circuit. */
    public function validateAndPublish(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'validation_publication', $user->can('editorial.publish'));
        $this->ready($user, $article);
        $this->move($user, $article, [Status::RELECTURE], Status::VALIDE, 'validation');
        $this->publish($user, $id);
    }

    public function schedule(CurrentUser $user, int $id, string $utc): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'programmation', $user->can('editorial.publish'));
        $this->ready($user, $article);
        $at = $this->futureTime($user, $article, $utc);
        $this->move($user, $article, [Status::VALIDE, Status::PROGRAMME], Status::PROGRAMME, 'programmation', ['scheduled_at' => $at]);
        $this->emit('scheduled', $this->load($id));
    }

    public function unschedule(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'deprogrammation', $user->can('editorial.publish'));
        $this->move($user, $article, [Status::PROGRAMME], Status::VALIDE, 'deprogrammation', ['scheduled_at' => null]);
    }

    public function publish(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'publication', $user->can('editorial.publish'));
        $this->ready($user, $article);
        $this->doPublish($user, $article, $this->clock->stamp());
    }

    public function unpublish(CurrentUser $user, int $id, string $reason, string $noticeFr = '', string $noticeEn = ''): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'depublication', $user->can('editorial.unpublish'));
        $reason = $this->reason($user, $article, $reason, 'La dépublication exige un motif.');
        $this->move($user, $article, [Status::PUBLIE], Status::DEPUBLIE, 'depublication', [
            'unpublished_at' => $this->clock->stamp(),
            'unpublish_reason' => $reason,
            'unpublish_notice_fr' => trim(strip_tags($noticeFr)) ?: null,
            'unpublish_notice_en' => trim(strip_tags($noticeEn)) ?: null,
        ], $reason);
        $this->emit('unpublished', $this->load($id));
    }

    public function trash(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'corbeille', $this->mayTrash($user, $article));
        $this->move($user, $article, [Status::BROUILLON], Status::CORBEILLE, 'corbeille', ['trashed_at' => $this->clock->stamp()]);
    }

    public function restoreFromTrash(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'restauration_corbeille', $this->mayTrash($user, $article));
        if ($article['status'] === Status::CORBEILLE && $this->trashExpired($article)) {
            $this->refuse($user, $article, 'restauration_corbeille', ArticleRefused::conflict('Plus de 30 jours dans la corbeille : l’article va être supprimé définitivement.'));
        }
        $this->move($user, $article, [Status::CORBEILLE], Status::BROUILLON, 'restauration_corbeille', ['trashed_at' => null]);
    }

    /** Marque « relue » d'une langue (US17) : secrétariat ou rédacteur en chef, jamais le rédacteur de la langue. */
    public function markReviewed(CurrentUser $user, int $id, string $lang): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'relue', $user->can('editorial.review'));
        $translation = $this->articles->translation($id, $lang);
        if (in_array($article['status'], [Status::BROUILLON, Status::CORBEILLE], true)) {
            $this->refuse($user, $article, 'relue', ArticleRefused::conflict('Un brouillon se relit une fois proposé.'));
        }
        if (!$this->articles->isComplete($translation)) {
            $this->refuse($user, $article, 'relue', ArticleRefused::invalid('Version ' . self::langName($lang) . ' incomplète : titre, chapeau et texte sont nécessaires.'));
        }
        if ((int) $translation['written_by'] === $user->id) {
            $this->refuse($user, $article, 'relue', ArticleRefused::forbidden('Vous avez rédigé cette version : un autre membre du secrétariat ou le rédacteur en chef la relit.'));
        }
        $this->pdo->prepare('UPDATE article_translations SET reviewed_by = ?, reviewed_at = ? WHERE id = ?')->execute([$user->id, $this->clock->stamp(), $translation['id']]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.relue', 'article', $id, ["$lang.reviewed"]);
    }

    /**
     * Actions en lot : seules « programmer » (articles tous validés), « rubrique » et « corbeille » (brouillons) existent.
     * Tout ou rien : si un article du lot est refusé, aucun n'est modifié.
     *
     * @param list<int> $ids
     * @param array<string, mixed> $params
     */
    public function bulk(CurrentUser $user, string $action, array $ids, array $params = []): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $articles = array_map(fn (int $id) => $this->load($id), $ids);
        if ($ids === []) {
            throw ArticleRefused::invalid('Aucun article sélectionné.');
        }
        $refuse = function (ArticleRefused $e) use ($user, $action, $ids): never {
            $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.lot_refuse', 'article', implode(',', array_slice($ids, 0, 10)), ['status']);
            throw $e;
        };
        switch ($action) {
            case 'programmer':
                if (!$user->can('editorial.publish')) {
                    $refuse(ArticleRefused::forbidden('Seul le rédacteur en chef programme.'));
                }
                foreach ($articles as $a) {
                    if ($a['status'] !== Status::VALIDE) {
                        $refuse(ArticleRefused::conflict('Programmation en lot : tous les articles doivent être validés.'));
                    }
                    if (($problems = $this->problems($a)) !== []) {
                        $refuse(ArticleRefused::invalid('Article ' . $a['id'] . ' : ' . implode(' ', $problems)));
                    }
                }
                foreach ($ids as $id) {
                    $this->schedule($user, $id, (string) ($params['at'] ?? ''));
                }
                break;
            case 'rubrique':
                $target = (int) ($params['section_id'] ?? 0);
                foreach ($articles as $a) {
                    if (!$this->articles->canEdit($user, $a) || !$this->sections->allows($user, $target) || !$user->can('editorial.review')) {
                        $refuse(ArticleRefused::forbidden('Changement de rubrique en lot réservé au secrétariat et au rédacteur en chef, dans les rubriques autorisées.'));
                    }
                }
                foreach ($articles as $a) {
                    $this->pdo->prepare('UPDATE articles SET section_id = ?, updated_at = ? WHERE id = ?')->execute([$target, $this->clock->stamp(), $a['id']]);
                    $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.reglages', 'article', $a['id'], ['section']);
                    $this->emit('moved', $this->load((int) $a['id']) + ['previous_section_id' => (int) $a['section_id']]);
                }
                break;
            case 'corbeille':
                foreach ($articles as $a) {
                    if ($a['status'] !== Status::BROUILLON) {
                        $refuse(ArticleRefused::conflict('Seuls les brouillons vont à la corbeille ; un article publié se dépublie, un à la fois.'));
                    }
                    if (!$this->mayTrash($user, $a)) {
                        $refuse(ArticleRefused::forbidden('Vous ne pouvez pas mettre à la corbeille l’article ' . $a['id'] . '.'));
                    }
                }
                foreach ($ids as $id) {
                    $this->trash($user, $id);
                }
                break;
            default:
                $refuse(ArticleRefused::forbidden('Action en lot refusée : on ne publie, ne dépublie ni ne supprime en lot.'));
        }

        return count($ids);
    }

    // ---------- Reprise (US18, contracts/workflow.md « Articles repris ») ----------

    /** Vérifié, un article à la fois, par le secrétariat ou le rédacteur en chef ; tout point bloquant l'empêche. */
    public function verifyImported(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'verification', $user->can('reprise.verify') && $article['origin'] === 'repris');
        if ($article['status'] === Status::A_VERIFIER) {
            $this->ready($user, $article);
        }
        $this->move($user, $article, [Status::A_VERIFIER], Status::VERIFIE, 'verification', ['return_reason' => null]);
    }

    /** Renvoyé avec un motif ; il revient « à vérifier » dès qu'il est corrigé (contentChanged). */
    public function returnImported(CurrentUser $user, int $id, string $reason): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'renvoi_reprise', $user->can('reprise.verify') && $article['origin'] === 'repris');
        $reason = $this->reason($user, $article, $reason, 'Le renvoi exige un motif.');
        $this->move($user, $article, [Status::A_VERIFIER], Status::RENVOYE, 'renvoi_reprise', ['return_reason' => $reason], $reason);
    }

    /**
     * Mise en ligne d'un article vérifié, à sa date d'origine (exception nommée de FR-003 : appelée
     * pour chaque article vérifié du lot par Reprise::publishBatch, rédacteur en chef seulement).
     */
    public function publishImported(CurrentUser $user, int $id): void
    {
        $article = $this->load($id);
        $this->allow($user, $article, 'publication_reprise', $user->can('reprise.manage') && $user->can('editorial.publish') && $article['origin'] === 'repris');
        $at = $article['original_published_at'] ?: $this->clock->stamp();
        $this->move($user, $article, [Status::VERIFIE], Status::PUBLIE, 'publication_reprise', [
            'published_at' => $at,
            'first_published_at' => $article['first_published_at'] ?? $at,
        ]);
        $this->emit('published', $this->load($id));
    }

    // ---------- Système (cron) ----------

    /** Publie les articles programmés dont l'heure est passée, même si un passage du cron a été manqué. */
    public function publishDue(): int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM articles WHERE status = 'programme' AND scheduled_at <= ? ORDER BY scheduled_at, id");
        $stmt->execute([$this->clock->stamp()]);
        $n = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $article = $this->load((int) $id);
            $this->doPublish(null, $article, (string) $article['scheduled_at']);
            $n++;
        }

        return $n;
    }

    /** Supprime définitivement les brouillons restés plus de 30 jours dans la corbeille. */
    public function purgeTrash(): int
    {
        $limit = gmdate('Y-m-d H:i:s', strtotime($this->clock->stamp() . ' UTC') - self::TRASH_DAYS * 86400);
        $stmt = $this->pdo->prepare("SELECT id FROM articles WHERE status = 'corbeille' AND trashed_at < ? AND first_published_at IS NULL");
        $stmt->execute([$limit]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $this->pdo->beginTransaction();
            foreach (['article_notes', 'article_versions', 'article_translations'] as $table) {
                $this->pdo->prepare("DELETE FROM $table WHERE article_id = ?")->execute([$id]);
            }
            foreach ($this->dependents() as $table) {
                $this->pdo->prepare("DELETE FROM $table WHERE article_id = ?")->execute([$id]);
            }
            $this->pdo->prepare("DELETE FROM workflow_events WHERE subject_type = 'article' AND subject_id = ?")->execute([$id]);
            $this->pdo->prepare('DELETE FROM articles WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
            $this->audit->record(null, AuditLog::EDITORIAL, 'article.suppression_definitive', 'article', (int) $id);
        }

        return count($ids);
    }

    // ---------- Lecture ----------

    /** @return list<array<string, mixed>> */
    public function events(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT e.*, u.name AS user_name FROM workflow_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.subject_type = 'article' AND e.subject_id = ? ORDER BY e.id");
        $stmt->execute([$id]);

        return $stmt->fetchAll();
    }

    /**
     * Ce qui empêche de valider, programmer ou publier (vide si rien).
     *
     * @return list<string>
     */
    public function problems(array $article): array
    {
        $translations = $this->articles->translations((int) $article['id']);
        $problems = [];
        $langs = $article['origin'] === 'repris' ? ['fr'] : Articles::LANGS;
        foreach ($langs as $lang) {
            $t = $translations[$lang] ?? null;
            if ($t === null || !$this->articles->isComplete($t)) {
                $problems[] = 'Version ' . self::langName($lang) . ' incomplète (titre, chapeau ou texte manquant).';
            } elseif ($article['origin'] !== 'repris' && $t['reviewed_at'] === null) {
                $problems[] = 'Version ' . self::langName($lang) . ' non relue.';
            }
        }
        foreach ($this->checks as $check) {
            $problems = [...$problems, ...$check($article, $translations)];
        }

        return $problems;
    }

    /**
     * Boutons du circuit proposés dans l'éditeur, selon l'état et les droits.
     *
     * @return array<string, mixed>
     */
    public function actionsFor(CurrentUser $user, array $article): array
    {
        $s = $article['status'];
        $review = $user->can('editorial.review');
        $publish = $user->can('editorial.publish');
        $actions = [];
        if ($s === Status::BROUILLON && $user->can('editorial.write') && $this->articles->canEdit($user, $article)) {
            $actions[] = 'proposer';
        }
        if ($s === Status::PROPOSE && $review) {
            $actions[] = 'relire';
        }
        if ($s === Status::RELECTURE && $review) {
            array_push($actions, 'renvoyer', 'valider');
        }
        if ($s === Status::RELECTURE && $publish) {
            $actions[] = 'valider-publier';
        }
        if (in_array($s, [Status::VALIDE, Status::PROGRAMME], true) && $publish) {
            array_push($actions, 'programmer', 'publier');
        }
        if ($s === Status::PROGRAMME && $publish) {
            $actions[] = 'deprogrammer';
        }
        if ($s === Status::PUBLIE && $user->can('editorial.unpublish')) {
            $actions[] = 'depublier';
        }
        if ($s === Status::BROUILLON && $this->mayTrash($user, $article)) {
            $actions[] = 'corbeille';
        }
        if ($s === Status::CORBEILLE && $this->mayTrash($user, $article) && !$this->trashExpired($article)) {
            $actions[] = 'restaurer';
        }
        $translations = $this->articles->translations((int) $article['id']);
        $reviewable = [];
        if ($review && !in_array($s, [Status::BROUILLON, Status::CORBEILLE], true)) {
            foreach (Articles::LANGS as $lang) {
                $t = $translations[$lang];
                if ($t['reviewed_at'] === null && $this->articles->isComplete($t) && (int) $t['written_by'] !== $user->id) {
                    $reviewable[] = $lang;
                }
            }
        }

        return [
            'actions' => $actions,
            'reviewable' => $reviewable,
            'problems' => in_array($s, [Status::RELECTURE, Status::VALIDE, Status::PROGRAMME], true) ? $this->problems($article) : [],
            'events' => $this->events((int) $article['id']),
            'labels' => Status::LABELS,
        ];
    }

    // ---------- Interne ----------

    /** Réaction à une modification du contenu (branchée sur Articles::onChange dans services.php). */
    public function contentChanged(array $article, CurrentUser $user, array $fields): void
    {
        $content = array_filter($fields, fn ($f) => str_contains($f, '.'));
        if ($content === []) {
            return;
        }
        if (in_array($article['status'], [Status::VALIDE, Status::PROGRAMME], true)) {
            // Toute modification du contenu d'un article validé ou programmé le renvoie en relecture
            $this->write($user, $article, Status::RELECTURE, ['scheduled_at' => null], 'Modification du contenu');
        } elseif ($article['status'] === Status::RENVOYE) {
            $this->write($user, $article, Status::A_VERIFIER, [], 'Corrigé après renvoi');
        } elseif ($article['status'] === Status::PUBLIE) {
            $this->emit('corrected', $article);
        }
    }

    private function doPublish(?CurrentUser $user, array $article, string $at): void
    {
        $fields = ['published_at' => $at, 'scheduled_at' => null, 'first_published_at' => $article['first_published_at'] ?? $at];
        if ($user !== null) {
            $this->move($user, $article, [Status::VALIDE, Status::PROGRAMME], Status::PUBLIE, 'publication', $fields);
        } else {
            $this->write(null, $article, Status::PUBLIE, $fields, 'Publication programmée');
            $this->audit->record(null, AuditLog::EDITORIAL, 'article.publication_programmee', 'article', (int) $article['id'], ['status']);
        }
        $this->emit('published', $this->load((int) $article['id']));
    }

    /**
     * @param list<string> $from
     * @param array<string, mixed> $fields
     */
    private function move(CurrentUser $user, array $article, array $from, string $to, string $action, array $fields = [], ?string $reason = null): void
    {
        if (!in_array($article['status'], $from, true)) {
            $this->refuse($user, $article, $action, ArticleRefused::conflict(sprintf(
                'Action impossible : l’article est « %s ».',
                Status::label((string) $article['status']),
            )));
        }
        $this->write($user, $article, $to, $fields, $reason);
        $this->audit->record($user->id, AuditLog::EDITORIAL, "article.$action", 'article', (int) $article['id'], ['status', ...array_keys($fields)]);
    }

    /** @param array<string, mixed> $fields */
    private function write(?CurrentUser $user, array $article, string $to, array $fields, ?string $reason): void
    {
        $now = $this->clock->stamp();
        $fields = ['status' => $to, 'updated_at' => $now] + $fields;
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($fields)));
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("UPDATE articles SET $sets WHERE id = ?")->execute([...array_values($fields), $article['id']]);
            $this->pdo->prepare('INSERT INTO workflow_events (subject_type, subject_id, from_status, to_status, user_id, reason, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute(['article', $article['id'], $article['status'], $to, $user?->id, $reason, $now]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    private function allow(CurrentUser $user, array $article, string $action, bool $allowed): void
    {
        if (!$allowed || !$this->sections->allows($user, (int) $article['section_id'])) {
            $this->refuse($user, $article, $action, ArticleRefused::forbidden('Vous n’avez pas le droit de faire cette action sur cet article.'));
        }
    }

    private function refuse(CurrentUser $user, array $article, string $action, ArticleRefused $e): never
    {
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'article.transition_refusee', 'article', (int) $article['id'], ['status']);
        throw $e;
    }

    private function ready(CurrentUser $user, array $article): void
    {
        $problems = $this->problems($article);
        if ($problems !== []) {
            $this->refuse($user, $article, 'controle', ArticleRefused::invalid(implode(' ', $problems)));
        }
    }

    private function reason(CurrentUser $user, array $article, string $reason, string $message): string
    {
        $reason = trim(strip_tags($reason));
        if (mb_strlen($reason) < self::MIN_REASON) {
            $this->refuse($user, $article, 'motif', ArticleRefused::invalid($message));
        }

        return mb_substr($reason, 0, 2000);
    }

    private function futureTime(CurrentUser $user, array $article, string $utc): string
    {
        $time = strtotime($utc . ' UTC');
        if ($time === false || $time <= strtotime($this->clock->stamp() . ' UTC')) {
            $this->refuse($user, $article, 'programmation', ArticleRefused::invalid('Choisissez une date et une heure à venir.'));
        }

        return gmdate('Y-m-d H:i:00', $time);
    }

    private function mayTrash(CurrentUser $user, array $article): bool
    {
        return $this->sections->allows($user, (int) $article['section_id'])
            && ((int) $article['created_by'] === $user->id || $user->can('editorial.review'));
    }

    private function trashExpired(array $article): bool
    {
        return $article['trashed_at'] !== null
            && strtotime($this->clock->stamp() . ' UTC') - strtotime($article['trashed_at'] . ' UTC') > self::TRASH_DAYS * 86400;
    }

    /** @return array<string, mixed> */
    private function load(int $id): array
    {
        return $this->articles->find($id) ?? throw ArticleRefused::invalid('Article introuvable.');
    }

    /** Tables de liaison ajoutées par les phases suivantes (mots-clés, auteurs, dossiers, une). */
    private function dependents(): array
    {
        $tables = [];
        foreach (['article_tags', 'article_authors', 'dossier_articles', 'front_slots', 'article_media'] as $table) {
            try {
                $this->pdo->query("SELECT 1 FROM $table LIMIT 1");
                $tables[] = $table;
            } catch (\PDOException) {
            }
        }

        return $tables;
    }

    private function emit(string $event, array $article): void
    {
        foreach ($this->listeners[$event] ?? [] as $listener) {
            $listener($article);
        }
    }

    public static function langName(string $lang): string
    {
        return $lang === 'en' ? 'anglaise' : 'française';
    }
}
