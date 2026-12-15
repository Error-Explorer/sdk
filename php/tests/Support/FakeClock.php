<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Support;

use ErrorExplorer\Support\Clock;

final class FakeClock extends Clock
{
    public float $time;
    /** @var list<float> */
    public array $sleeps = [];

    public function __construct(float $time = 1797220800.25)
    {
        $this->time = $time;
    }

    public function now(): float
    {
        return $this->time;
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->time += $seconds;
    }
}
