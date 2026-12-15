<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Event\Stacktrace;
use ErrorExplorer\Tests\Fixtures\Catalogue;
use PHPUnit\Framework\TestCase;

final class StacktraceTest extends TestCase
{
    public function testFramesFromThrownToEntryPointWithTheirOwnFunction(): void
    {
        $frames = (new Stacktrace(\dirname(__DIR__, 2), [], 2))->fromThrowable($this->thrown());

        // Le throw est dans la fonction anonyme, appelée par Db::query, appelée par Catalogue::find.
        self::assertSame('tests/Fixtures/Catalogue.php', $frames[0]['filename']);
        self::assertSame(12, $frames[0]['lineno']);
        self::assertSame('{closure}', $frames[0]['function']);
        self::assertTrue($frames[0]['in_app']);
        self::assertSame("            throw new \\RuntimeException('Produit introuvable : '.\$id);", $frames[0]['context_line']);
        self::assertSame(['    {', "        \\Acme\\Db::query(function () use (\$id): void {"], $frames[0]['pre_context']);
        self::assertSame(['        });', '    }'], $frames[0]['post_context']);

        self::assertSame('tests/Fixtures/vendor/acme/Db.php', $frames[1]['filename']);
        self::assertSame('query', $frames[1]['function']);
        self::assertSame('Acme\Db', $frames[1]['module']);
        self::assertFalse($frames[1]['in_app']);

        self::assertSame('tests/Fixtures/Catalogue.php', $frames[2]['filename']);
        self::assertSame('find', $frames[2]['function']);
        self::assertSame(ltrim(Catalogue::class, '\\'), $frames[2]['module']);
        // PHP 7 date l'appel sur plusieurs lignes de sa dernière ligne, PHP 8 de la première.
        self::assertContains($frames[2]['lineno'], [11, 13]);

        foreach ($frames as $frame) {
            self::assertArrayNotHasKey('args', $frame);
            self::assertArrayNotHasKey('vars', $frame);
        }
    }

    public function testFramesOutsideTheProjectAreNotInApp(): void
    {
        $stack = new Stacktrace('/srv/boutique', ['var/cache'], 0);

        self::assertTrue($stack->inApp('/srv/boutique/src/Kernel.php'));
        self::assertFalse($stack->inApp('/srv/boutique/vendor/symfony/http-kernel/Kernel.php'));
        self::assertFalse($stack->inApp('/srv/boutique/wp-content/plugins/x/vendor/a.php'));
        self::assertFalse($stack->inApp('/srv/boutique/var/cache/prod/Container.php'));
        self::assertFalse($stack->inApp('/usr/share/php/PEAR.php'));
        self::assertTrue((new Stacktrace(null, [], 0))->inApp('/var/www/site/index.php'));
        self::assertFalse((new Stacktrace(null, [], 0))->inApp('/var/www/site/wp-includes/load.php'));
    }

    public function testLongStacksKeepFirstAndLastFifty(): void
    {
        $trace = [];
        for ($i = 1; $i <= 150; ++$i) {
            $trace[] = ['file' => '/srv/app/f'.$i.'.php', 'line' => $i, 'function' => 'f'.$i];
        }
        $frames = (new Stacktrace('/srv/app', [], 0))->build('/srv/app/f0.php', 1, $trace);

        self::assertCount(100, $frames);
        self::assertSame('f0.php', $frames[0]['filename']);
        self::assertSame('f150.php', $frames[99]['filename']);
        self::assertNull($frames[99]['function']);
    }

    public function testInternalCallHasFunctionWithoutFile(): void
    {
        $frames = (new Stacktrace('/srv/app', [], 0))->build('/srv/app/a.php', 3, [
            ['function' => '{closure}'],
            ['file' => '/srv/app/b.php', 'line' => 9, 'function' => 'array_map'],
        ]);

        self::assertSame(['filename' => 'a.php', 'abs_path' => '/srv/app/a.php', 'function' => '{closure}', 'lineno' => 3, 'in_app' => true], $frames[0]);
        self::assertSame(['function' => 'array_map', 'in_app' => false], $frames[1]);
        self::assertSame(['filename' => 'b.php', 'abs_path' => '/srv/app/b.php', 'function' => null, 'lineno' => 9, 'in_app' => true], $frames[2]);
    }

    private function thrown(): \Throwable
    {
        try {
            (new Catalogue())->find(12);
        } catch (\RuntimeException $e) {
            return $e;
        }
        self::fail('Aucune exception levée');
    }
}
