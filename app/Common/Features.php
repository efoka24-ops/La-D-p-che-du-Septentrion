<?php

declare(strict_types=1);

namespace App\Common;

/**
 * Réglages de jalon (plan, point 17) : ce qui dépend d'un jalon non livré est masqué
 * sur le site et dans le back-office, et ses routes répondent 404.
 *
 *   mvp : toujours actif
 *   v2  : abonnement, commentaires, lettres, alertes, corrections publiques, droit de réponse
 *   v3  : direct, statistiques d'audience
 */
final class Features
{
    public const MVP = 'mvp';
    public const V2 = 'v2';
    public const V3 = 'v3';

    public function __construct(private bool $v2 = false, private bool $v3 = false)
    {
    }

    public static function fromConfig(Config $config): self
    {
        return new self($config->bool('FEATURES_V2'), $config->bool('FEATURES_V3'));
    }

    public function enabled(string $milestone): bool
    {
        return match ($milestone) {
            self::MVP => true,
            self::V2 => $this->v2,
            // La V3 suppose la V2 livrée.
            self::V3 => $this->v2 && $this->v3,
            default => false,
        };
    }
}
