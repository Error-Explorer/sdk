<?php

declare(strict_types=1);

namespace ErrorExplorer\Storage;

/**
 * APCu : mémoire partagée par tous les processus PHP-FPM d'un pool.
 *
 * @internal
 */
final class ApcuStore implements Store
{
    private const LOCK_WAIT_US = 50000;
    private const TTL = 86400;

    private string $prefix;

    public function __construct(string $namespace)
    {
        $this->prefix = 'error-explorer:'.$namespace.':';
    }

    public static function supported(): bool
    {
        return \function_exists('apcu_enabled') && apcu_enabled();
    }

    public function isAvailable(): bool
    {
        return self::supported();
    }

    public function get(string $key): ?array
    {
        $value = apcu_fetch($this->prefix.$key, $found);

        return $found && \is_array($value) ? $value : null;
    }

    public function update(string $key, callable $update): bool
    {
        $lock = $this->prefix.$key.':lock';
        $waited = 0;
        while (!apcu_add($lock, 1, 5)) {
            if ($waited >= self::LOCK_WAIT_US) {
                return false;
            }
            usleep(1000);
            $waited += 1000;
        }
        try {
            $value = $update($this->get($key));
            if (null === $value) {
                apcu_delete($this->prefix.$key);

                return true;
            }

            return true === apcu_store($this->prefix.$key, $value, self::TTL);
        } finally {
            apcu_delete($lock);
        }
    }
}
