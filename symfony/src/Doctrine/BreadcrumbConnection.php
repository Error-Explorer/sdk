<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony\Doctrine;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use ErrorExplorer\ErrorExplorer;

/** @internal */
final class BreadcrumbConnection extends AbstractConnectionMiddleware
{
    public function prepare(string $sql): Statement
    {
        self::record($sql);

        return parent::prepare($sql);
    }

    public function query(string $sql): Result
    {
        self::record($sql);

        return parent::query($sql);
    }

    public function exec(string $sql): int|string
    {
        self::record($sql);

        return parent::exec($sql);
    }

    public function beginTransaction(): void
    {
        self::record('BEGIN');
        parent::beginTransaction();
    }

    public function commit(): void
    {
        self::record('COMMIT');
        parent::commit();
    }

    public function rollBack(): void
    {
        self::record('ROLLBACK');
        parent::rollBack();
    }

    private static function record(string $sql): void
    {
        ErrorExplorer::addBreadcrumb(['type' => 'query', 'category' => 'sql', 'message' => $sql]);
    }
}
