<?php

declare(strict_types=1);

namespace ErrorExplorer;

use ErrorExplorer\Support\Clock;
use ErrorExplorer\Support\Text;

/**
 * Ce que l'application ajoute à chaque événement : utilisateur, tags, contextes, données libres et fil d'Ariane.
 */
final class Scope
{
    private const MAX_BREADCRUMBS = 100;
    private const BREADCRUMB_TYPES = ['navigation', 'click', 'input', 'http', 'query', 'log', 'console', 'default'];
    private const LEVELS = ['fatal', 'error', 'warning', 'info', 'debug'];

    /** @var array<string, string> */
    private array $user = [];
    /** @var array<array-key, string> une clé numérique (« 0 ») devient un entier */
    private array $tags = [];
    /** @var array<string, array<mixed>> */
    private array $contexts = [];
    /** @var array<string, mixed> */
    private array $extra = [];
    /** @var list<array<string, mixed>> */
    private array $breadcrumbs = [];
    /** @var list<string>|null */
    private ?array $fingerprint = null;

    /** @param array{id?: string|int, email?: string, username?: string}|null $user */
    public function setUser(?array $user): void
    {
        $this->user = [];
        foreach (['id' => 128, 'email' => 254, 'username' => 128] as $field => $max) {
            $value = $user[$field] ?? null;
            if (\is_string($value) || \is_int($value)) {
                $this->user[$field] = Text::cut((string) $value, $max);
            }
        }
    }

    /** Ignoré si la clé ne respecte pas le protocole (≤ 32 caractères `A-Za-z0-9_.:-`) ou s'il y a déjà 50 tags. */
    public function setTag(string $key, string $value): void
    {
        if (1 !== preg_match('/^[A-Za-z0-9_.:-]{1,32}$/', $key) || (!isset($this->tags[$key]) && \count($this->tags) >= 50)) {
            return;
        }
        $this->tags[$key] = Text::cut($value, 200);
    }

    /** @param array<mixed>|null $context null pour le retirer */
    public function setContext(string $name, ?array $context): void
    {
        if (null === $context) {
            unset($this->contexts[$name]);

            return;
        }
        $this->contexts[$name] = $context;
    }

    /** @param mixed $value */
    public function setExtra(string $key, $value): void
    {
        $this->extra[$key] = $value;
    }

    /** @param list<string>|null $fingerprint regroupement imposé ; `{{ default }}` insère l'empreinte calculée */
    public function setFingerprint(?array $fingerprint): void
    {
        $this->fingerprint = $fingerprint;
    }

    /**
     * @param array{type?: string, category?: string, message?: string, level?: string, data?: array<mixed>, timestamp?: float} $crumb
     */
    public function addBreadcrumb(array $crumb, ?float $now = null): void
    {
        $type = $crumb['type'] ?? 'default';
        $entry = [
            'timestamp' => Clock::format($crumb['timestamp'] ?? $now ?? microtime(true)),
            'type' => \in_array($type, self::BREADCRUMB_TYPES, true) ? $type : 'default',
        ];
        if (isset($crumb['category']) && '' !== $crumb['category']) {
            $entry['category'] = Text::cut($crumb['category'], 64);
        }
        if (isset($crumb['message']) && '' !== $crumb['message']) {
            $entry['message'] = Text::cut($crumb['message'], 1000);
        }
        if (isset($crumb['level']) && \in_array($crumb['level'], self::LEVELS, true)) {
            $entry['level'] = $crumb['level'];
        }
        if (isset($crumb['data']) && [] !== $crumb['data']) {
            $entry['data'] = $crumb['data'];
        }
        $this->breadcrumbs[] = $entry;
        if (\count($this->breadcrumbs) > self::MAX_BREADCRUMBS) {
            array_shift($this->breadcrumbs);
        }
    }

    public function clear(): void
    {
        $this->user = $this->tags = $this->contexts = $this->extra = $this->breadcrumbs = [];
        $this->fingerprint = null;
    }

    /** @return array<string, string> */
    public function user(): array
    {
        return $this->user;
    }

    /** @return array<array-key, string> */
    public function tags(): array
    {
        return $this->tags;
    }

    /** @return array<string, array<mixed>> */
    public function contexts(): array
    {
        return $this->contexts;
    }

    /** @return array<string, mixed> */
    public function extra(): array
    {
        return $this->extra;
    }

    /** @return list<array<string, mixed>> */
    public function breadcrumbs(): array
    {
        return $this->breadcrumbs;
    }

    /** @return list<string>|null */
    public function fingerprint(): ?array
    {
        return $this->fingerprint;
    }
}
