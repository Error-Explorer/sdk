<?php

declare(strict_types=1);

namespace ErrorExplorer\Storage;

/**
 * Mémoire du seul processus en cours : sert aux tests et quand aucun stockage partagé n'est possible
 * (`available` à false : les signaux partent alors un par un, `count: 1`).
 *
 * @internal
 */
final class MemoryStore implements Store
{
    /** @var array<string, array<mixed>> */
    private array $values = [];
    private bool $available;

    public function __construct(bool $available = true)
    {
        $this->available = $available;
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function get(string $key): ?array
    {
        return $this->values[$key] ?? null;
    }

    public function update(string $key, callable $update): bool
    {
        if (!$this->available) {
            return false;
        }
        $value = $update($this->values[$key] ?? null);
        if (null === $value) {
            unset($this->values[$key]);
        } else {
            $this->values[$key] = $value;
        }

        return true;
    }
}
