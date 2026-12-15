<?php

declare(strict_types=1);

namespace ErrorExplorer\Security;

use ErrorExplorer\Storage\Store;

/**
 * Regroupement des signaux de sécurité (§4.4) : par signal et par adresse, sur une fenêtre fixe de 60 s, dans la
 * mémoire partagée. Une fenêtre part quand elle est close (à la fin d'une requête suivante) ou dès 1 000
 * occurrences. Sans mémoire partagée, ou si le verrou n'est pas obtenu, l'occurrence part seule (`count: 1`) et
 * le serveur regroupe.
 *
 * @internal
 *
 * @phpstan-type Window array{signal: string, ip: string, count: int, start: float, end: float, samples: list<array<string, mixed>>, paths: int, accounts: int}
 * @phpstan-type Stored array{signal: string, ip: string, count: int, start: float, end: float, samples: list<array<string, mixed>>, paths: array<string, int>, accounts: array<string, int>}
 */
final class SignalAggregator
{
    public const SIGNALS = ['not_found', 'auth_failure', 'access_denied', 'blocked'];
    public const WINDOW = 60;
    private const FLUSH_AT = 1000;
    private const MAX_WINDOWS = 200;
    private const MAX_DISTINCT = 200;
    private const KEY = 'signals';

    private Store $store;

    public function __construct(Store $store)
    {
        $this->store = $store;
    }

    /**
     * Compte une occurrence. Rend les fenêtres à envoyer tout de suite : l'occurrence seule si le stockage
     * partagé manque, la fenêtre si elle atteint 1 000 occurrences, la plus ancienne si trop d'adresses sont
     * suivies en même temps.
     *
     * @param array<string, mixed> $sample
     *
     * @return list<Window>
     */
    public function record(string $signal, string $ip, array $sample, float $now, ?string $account = null): array
    {
        $start = floor($now / self::WINDOW) * self::WINDOW;
        $path = \is_string($sample['path'] ?? null) ? $sample['path'] : '';
        $accountHash = null === $account || '' === $account ? null : 'a'.substr(sha1($account), 0, 16);
        $due = [];
        $stored = $this->store->update(self::KEY, static function (?array $state) use ($signal, $ip, $sample, $start, $now, $path, $accountHash, &$due): array {
            $windows = self::windows($state);
            $id = $signal.'|'.$ip.'|'.(int) $start;
            $window = $windows[$id] ?? [
                'signal' => $signal, 'ip' => $ip, 'count' => 0, 'start' => $start, 'end' => $start + self::WINDOW,
                'samples' => [], 'paths' => [], 'accounts' => [],
            ];
            ++$window['count'];
            $pathHash = 'p'.substr(sha1($path), 0, 12);
            if (!isset($window['paths'][$pathHash]) && \count($window['samples']) < 10) {
                $window['samples'][] = $sample;
            }
            if (\count($window['paths']) < self::MAX_DISTINCT) {
                $window['paths'][$pathHash] = 1;
            }
            if (null !== $accountHash && \count($window['accounts']) < self::MAX_DISTINCT) {
                $window['accounts'][$accountHash] = 1;
            }
            if ($window['count'] >= self::FLUSH_AT) {
                $window['end'] = min($window['end'], $now);
                $due[] = $window;
                unset($windows[$id]);
            } else {
                $windows[$id] = $window;
            }
            while (\count($windows) > self::MAX_WINDOWS) {
                $oldest = (string) array_key_first($windows);
                $window = $windows[$oldest];
                $window['end'] = min($window['end'], $now);
                $due[] = $window;
                unset($windows[$oldest]);
            }

            return ['windows' => $windows];
        });
        if (!$stored) {
            return [self::export(['signal' => $signal, 'ip' => $ip, 'count' => 1, 'start' => $now, 'end' => $now, 'samples' => [$sample], 'paths' => ['p' => 1], 'accounts' => null === $accountHash ? [] : [$accountHash => 1]])];
        }

        return array_map([self::class, 'export'], $due);
    }

    /**
     * Fenêtres closes, retirées du stockage. L'état reste petit (200 fenêtres, 200 chemins et 200 comptes
     * distincts au plus chacune) : il est relu à chaque fin de requête.
     *
     * @return list<Window>
     */
    public function collect(float $now): array
    {
        $closed = static function (array $window) use ($now): bool {
            return $window['end'] <= $now;
        };
        if ([] === array_filter(self::windows($this->store->get(self::KEY)), $closed)) {
            return [];
        }
        $due = [];
        $this->store->update(self::KEY, static function (?array $state) use ($closed, &$due): ?array {
            $windows = self::windows($state);
            foreach ($windows as $id => $window) {
                if ($closed($window)) {
                    $due[] = $window;
                    unset($windows[$id]);
                }
            }

            return [] === $windows ? null : ['windows' => $windows];
        });

        return array_map([self::class, 'export'], $due);
    }

    /**
     * Fenêtres relues dans le stockage ; une entrée abîmée est ignorée.
     *
     * @param array<mixed>|null $state
     *
     * @return array<string, Stored>
     */
    private static function windows(?array $state): array
    {
        $windows = [];
        foreach (\is_array($state['windows'] ?? null) ? $state['windows'] : [] as $id => $window) {
            if (!\is_array($window) || !\is_string($window['signal'] ?? null) || !\is_string($window['ip'] ?? null)
                || !\is_int($window['count'] ?? null) || !is_numeric($window['start'] ?? null) || !is_numeric($window['end'] ?? null)) {
                continue;
            }
            $samples = [];
            foreach (\is_array($window['samples'] ?? null) ? $window['samples'] : [] as $sample) {
                if (\is_array($sample)) {
                    $samples[] = self::stringKeys($sample);
                }
            }
            $windows[(string) $id] = [
                'signal' => $window['signal'],
                'ip' => $window['ip'],
                'count' => $window['count'],
                'start' => (float) $window['start'],
                'end' => (float) $window['end'],
                'samples' => $samples,
                'paths' => self::set($window['paths'] ?? null),
                'accounts' => self::set($window['accounts'] ?? null),
            ];
        }

        return $windows;
    }

    /**
     * @param mixed $value
     *
     * @return array<string, int>
     */
    private static function set($value): array
    {
        $set = [];
        foreach (\is_array($value) ? $value : [] as $key => $_) {
            $set[(string) $key] = 1;
        }

        return $set;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function stringKeys(array $data): array
    {
        $keyed = [];
        foreach ($data as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed;
    }

    /**
     * @param Stored $window
     *
     * @return Window
     */
    private static function export(array $window): array
    {
        return [
            'signal' => $window['signal'],
            'ip' => $window['ip'],
            'count' => $window['count'],
            'start' => $window['start'],
            'end' => $window['end'],
            'samples' => $window['samples'],
            'paths' => \count($window['paths']),
            'accounts' => \count($window['accounts']),
        ];
    }
}
