<?php

declare(strict_types=1);

namespace ErrorExplorer\Laravel\Tests;

use ErrorExplorer\Support\Clock;

/** Horloge avancée à la main : ferme la fenêtre d'une minute des signaux. */
final class FakeClock extends Clock
{
    public float $time = 1797220800.25;

    public function now(): float
    {
        return $this->time;
    }

    public function sleep(float $seconds): void
    {
        $this->time += $seconds;
    }
}
