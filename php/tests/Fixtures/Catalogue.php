<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Fixtures;

final class Catalogue
{
    public function find(int $id): void
    {
        \Acme\Db::query(function () use ($id): void {
            throw new \RuntimeException('Produit introuvable : '.$id);
        });
    }
}
