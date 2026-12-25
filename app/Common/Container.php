<?php

declare(strict_types=1);

namespace App\Common;

use Closure;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

/**
 * Petit conteneur PSR-11 : chaque service est une fabrique appelée une seule fois.
 * Les tests remplacent un service (horloge, SMS, e-mail) avec set() avant le premier get().
 */
final class Container implements ContainerInterface
{
    /** @var array<string, Closure(self):mixed> */
    private array $factories = [];
    /** @var array<string, mixed> */
    private array $instances = [];

    /** @param Closure(self):mixed $factory */
    public function factory(string $id, Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    public function set(string $id, mixed $instance): void
    {
        $this->instances[$id] = $instance;
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }
        if (!isset($this->factories[$id])) {
            throw new class ("Service inconnu : $id") extends RuntimeException implements NotFoundExceptionInterface {
            };
        }

        return $this->instances[$id] = ($this->factories[$id])($this);
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances) || isset($this->factories[$id]);
    }
}
