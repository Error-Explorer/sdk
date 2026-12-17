<?php

declare(strict_types=1);

namespace Acme;

final class Db
{
    public static function query(callable $callback): void
    {
        $callback();
    }
}
