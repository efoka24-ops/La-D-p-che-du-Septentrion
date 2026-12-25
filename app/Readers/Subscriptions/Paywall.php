<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Features;
use App\Newsroom\Blocks\Cleaned;
use App\Public\ArticlePage;
use PDO;

/**
 * Article payant (US12, scénario 1) : la page en cache, la même pour tous, porte le chapeau et les premiers
 * paragraphes ; la suite est demandée après le chargement (no-store) et servie seulement aux abonnés.
 * Avant la V2 (aucun moyen de s'abonner), les articles payants restent lisibles en entier.
 */
final class Paywall
{
    public const MAX_FREE_BLOCKS = 20;

    public function __construct(private PDO $pdo, private Clock $clock, private Features $features, private ArticlePage $page, private AuditLog $audit)
    {
    }

    public function enabled(): bool
    {
        return $this->features->enabled(Features::V2);
    }

    public function freeBlocks(): int
    {
        $value = $this->pdo->query("SELECT value FROM subscription_settings WHERE name = 'free_blocks'")->fetchColumn();

        return $value === false ? 3 : max(0, min(self::MAX_FREE_BLOCKS, (int) $value));
    }

    public function setFreeBlocks(CurrentUser $user, string|int $value): void
    {
        if (!$user->can('monetisation.manage')) {
            throw new SubscriptionRefused('forbidden');
        }
        $value = trim((string) $value);
        if (!ctype_digit($value) || (int) $value > self::MAX_FREE_BLOCKS) {
            throw new SubscriptionRefused('free_blocks');
        }
        $this->pdo->prepare("UPDATE subscription_settings SET value = ?, updated_at = ? WHERE name = 'free_blocks'")->execute([(string) (int) $value, $this->clock->stamp()]);
        $this->audit->record($user->id, AuditLog::ABONNEMENT, 'paywall.reglage', 'subscription_setting', 'free_blocks', ['free_blocks']);
    }

    /**
     * Coupe le corps d'un article payant : premiers blocs seulement, et marque la page.
     *
     * @param array<string, mixed> $built données de ArticlePage::build()
     * @param array<string, mixed> $translation
     * @return array<string, mixed>
     */
    public function cut(array $built, array $translation, string $lang): array
    {
        if (!$this->enabled() || !$built['paid']) {
            return $built;
        }
        $blocks = Cleaned::decode($translation['blocks'] ?? null);
        $built['body'] = $this->page->render(array_slice($blocks, 0, $this->freeCount(count($blocks))), $lang);
        $built['paywall'] = [
            'id' => (int) $built['id'],
            'rest' => SubscriptionUrls::to($lang, 'rest') . '/' . (int) $built['id'],
            'offer' => SubscriptionUrls::to($lang, 'offer'),
        ];

        return $built;
    }

    /** Suite de l'article, après les blocs gratuits. @param array<string, mixed> $translation */
    public function rest(array $translation, string $lang): string
    {
        $blocks = Cleaned::decode($translation['blocks'] ?? null);

        return $this->page->render(array_slice($blocks, $this->freeCount(count($blocks))), $lang);
    }

    /** Toujours au moins un bloc réservé aux abonnés quand l'article en a plusieurs. */
    private function freeCount(int $total): int
    {
        return $total <= 1 ? 0 : min($this->freeBlocks(), $total - 1);
    }
}
