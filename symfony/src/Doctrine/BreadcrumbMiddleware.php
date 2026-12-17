<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/** Requêtes SQL dans le fil d'Ariane (DBAL 4) : le texte de la requête seulement, jamais les valeurs liées. */
final class BreadcrumbMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(array $params): Driver\Connection
            {
                return new BreadcrumbConnection(parent::connect($params));
            }
        };
    }
}
