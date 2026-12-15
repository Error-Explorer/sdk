<?php

declare(strict_types=1);

namespace ErrorExplorer\Security;

use ErrorExplorer\Storage\Store;
use ErrorExplorer\Support\IpAddress;
use ErrorExplorer\Transport\Sender;

/**
 * Liste de blocage du site (§5) : gardée dans la mémoire partagée avec sa version, rafraîchie au plus tous les
 * `refresh_after` secondes après la réponse au visiteur. Injoignable, la dernière liste connue reste appliquée ;
 * sans liste connue, rien n'est bloqué.
 *
 * @internal
 */
final class Blocklist
{
    private const KEY = 'blocklist';
    private const LOCK_KEY = 'blocklist-refresh';
    private const MAX_ENTRIES = 10000;
    private const MIN_REFRESH = 30;
    private const DEFAULT_REFRESH = 60;

    private Store $store;
    /** @var array<mixed>|null */
    private ?array $state = null;
    private bool $loaded = false;

    public function __construct(Store $store)
    {
        $this->store = $store;
    }

    public function isBlocked(string $ip, float $now): bool
    {
        $ip = IpAddress::normalize($ip);
        if (null === $ip || IpAddress::isPrivate($ip)) {
            return false;
        }
        $state = $this->state();
        if (null === $state) {
            return false;
        }
        $exact = \is_array($state['exact'] ?? null) ? $state['exact'] : [];
        if (\array_key_exists($ip, $exact) && self::active($exact[$ip], $now)) {
            return true;
        }
        foreach (\is_array($state['ranges'] ?? null) ? $state['ranges'] : [] as $range) {
            if (\is_array($range) && \is_string($range[0] ?? null) && self::active($range[1] ?? null, $now) && IpAddress::inRange($ip, $range[0])) {
                return true;
            }
        }

        return false;
    }

    public function isRefreshDue(float $now): bool
    {
        if (!$this->store->isAvailable()) {
            return false;
        }
        $state = $this->state();

        return null === $state || !is_numeric($state['next'] ?? null) || (float) $state['next'] <= $now;
    }

    /** Une seule requête à la fois rafraîchit la liste, les autres continuent avec celle qu'elles ont. */
    public function refresh(Sender $sender, float $now): void
    {
        $acquired = false;
        $this->store->update(self::LOCK_KEY, static function (?array $lock) use ($now, &$acquired): array {
            if (\is_array($lock) && is_numeric($lock['until'] ?? null) && (float) $lock['until'] > $now) {
                return $lock;
            }
            $acquired = true;

            return ['until' => $now + 30];
        });
        if (!$acquired) {
            return;
        }
        $state = $this->state();
        $etag = \is_array($state) && \is_string($state['version'] ?? null) ? '"'.$state['version'].'"' : null;
        $response = $sender->get('/v1/blocklist', $etag);
        $refreshAfter = \is_array($state) && \is_int($state['refresh_after'] ?? null) ? $state['refresh_after'] : self::DEFAULT_REFRESH;
        $next = null;
        if (null !== $response && 200 === $response->status) {
            $next = self::parse($response->body, $now);
        }
        $this->store->update(self::KEY, static function (?array $current) use ($next, $now, $refreshAfter): array {
            if (null !== $next) {
                return $next;
            }
            // 304, panne, refus : la liste connue reste, on réessaie au prochain intervalle.
            $current = $current ?? ['exact' => [], 'ranges' => [], 'empty' => true];
            $current['next'] = $now + $refreshAfter;

            return $current;
        });
        $this->store->update(self::LOCK_KEY, static function (): ?array {
            return null;
        });
        $this->loaded = false;
    }

    /** @return array<mixed>|null */
    private static function parse(string $body, float $now): ?array
    {
        $data = json_decode($body, true);
        if (!\is_array($data) || 1 !== ($data['v'] ?? null) || !\is_array($data['entries'] ?? null)) {
            return null;
        }
        $exact = [];
        $ranges = [];
        foreach (\array_slice($data['entries'], 0, self::MAX_ENTRIES) as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $until = \is_string($entry['until'] ?? null) ? strtotime($entry['until']) : null;
            if (false === $until || (null !== $until && $until <= $now)) {
                continue;
            }
            if (\is_string($entry['ip'] ?? null)) {
                $ip = IpAddress::normalize($entry['ip']);
                if (null !== $ip) {
                    $exact[$ip] = $until;
                }
            } elseif (\is_string($entry['cidr'] ?? null) && IpAddress::isValidRange($entry['cidr'])) {
                $ranges[] = [$entry['cidr'], $until];
            }
        }
        $refresh = \is_int($data['refresh_after'] ?? null) ? max(self::MIN_REFRESH, min(3600, $data['refresh_after'])) : self::DEFAULT_REFRESH;

        return [
            // Repris tel quel dans If-None-Match : rien d'autre qu'un identifiant simple.
            'version' => \is_string($data['version'] ?? null) && 1 === preg_match('/^[A-Za-z0-9._-]{1,64}$/', $data['version']) ? $data['version'] : null,
            'refresh_after' => $refresh,
            'next' => $now + $refresh,
            'exact' => $exact,
            'ranges' => $ranges,
        ];
    }

    /** @param mixed $until */
    private static function active($until, float $now): bool
    {
        return null === $until || (is_numeric($until) && (float) $until > $now);
    }

    /** @return array<mixed>|null */
    private function state(): ?array
    {
        if (!$this->loaded) {
            $this->state = $this->store->get(self::KEY);
            $this->loaded = true;
        }

        return $this->state;
    }
}
