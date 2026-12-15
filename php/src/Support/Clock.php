<?php

declare(strict_types=1);

namespace ErrorExplorer\Support;

/**
 * Heure courante, remplaçable dans les tests.
 *
 * @internal
 */
class Clock
{
    public function now(): float
    {
        return microtime(true);
    }

    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) ($seconds * 1000000));
        }
    }

    /** RFC 3339 UTC avec millisecondes (§4.1). */
    public static function format(float $time): string
    {
        $seconds = (int) floor($time);
        $millis = min(999, (int) round(($time - $seconds) * 1000));

        return gmdate('Y-m-d\TH:i:s', $seconds).sprintf('.%03dZ', $millis);
    }
}
