<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Security\SignalAggregator;
use ErrorExplorer\Storage\ApcuStore;
use PHPUnit\Framework\TestCase;

/**
 * @requires extension apcu
 */
final class ApcuStoreTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ApcuStore::supported()) {
            self::markTestSkipped('APCu désactivé (apc.enable_cli=0).');
        }
        apcu_clear_cache();
    }

    public function testReadModifyWrite(): void
    {
        $store = new ApcuStore('site');

        self::assertNull($store->get('k'));
        self::assertTrue($store->update('k', static function (?array $v): array {
            return ['n' => 1 + ($v['n'] ?? 0)];
        }));
        $store->update('k', static function (?array $v): array {
            return ['n' => 1 + ($v['n'] ?? 0)];
        });
        self::assertSame(['n' => 2], $store->get('k'));
        self::assertNull((new ApcuStore('autre-site'))->get('k'));
        $store->update('k', static function (): ?array {
            return null;
        });
        self::assertNull($store->get('k'));
    }

    public function testLockHeldElsewhereFallsBack(): void
    {
        apcu_add('error-explorer:site:signals:lock', 1, 5);
        $due = (new SignalAggregator(new ApcuStore('site')))->record('not_found', '45.146.164.110', ['path' => '/.env'], 1797220830.0);

        self::assertCount(1, $due, 'verrou non obtenu : l\'occurrence part seule');
        self::assertSame(1, $due[0]['count']);
    }
}
