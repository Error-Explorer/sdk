<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Security\SignalAggregator;
use ErrorExplorer\Storage\FileStore;
use ErrorExplorer\Storage\MemoryStore;
use PHPUnit\Framework\TestCase;

final class SignalAggregatorTest extends TestCase
{
    private const T = 1797220830.0;

    public function testOccurrencesOfAWindowAreGrouped(): void
    {
        $signals = new SignalAggregator(new MemoryStore());
        foreach (['/.env', '/.env', '/wp-login.php', '/phpmyadmin/'] as $i => $path) {
            self::assertSame([], $signals->record('not_found', '45.146.164.110', ['path' => $path], self::T + $i));
        }
        $signals->record('not_found', '203.0.113.9', ['path' => '/a'], self::T);
        $signals->record('access_denied', '45.146.164.110', ['path' => '/admin'], self::T);

        self::assertSame([], $signals->collect(self::T + 29), 'fenêtre [1797220800, 1797220860) encore ouverte');
        $windows = $signals->collect(self::T + 30);

        self::assertCount(3, $windows);
        $scan = $windows[0];
        self::assertSame(4, $scan['count']);
        self::assertSame(3, $scan['paths']);
        self::assertSame(['/.env', '/wp-login.php', '/phpmyadmin/'], array_column($scan['samples'], 'path'));
        self::assertSame(1797220800.0, $scan['start']);
        self::assertSame(1797220860.0, $scan['end']);
        self::assertSame([], $signals->collect(self::T + 30), 'déjà retirées');
    }

    public function testAThousandOccurrencesAreSentAtOnce(): void
    {
        $signals = new SignalAggregator(new MemoryStore());
        for ($i = 1; $i < 1000; ++$i) {
            self::assertSame([], $signals->record('not_found', '45.146.164.110', ['path' => '/p'.$i], self::T));
        }
        $due = $signals->record('not_found', '45.146.164.110', ['path' => '/p1000'], self::T + 5);

        self::assertCount(1, $due);
        self::assertSame(1000, $due[0]['count']);
        self::assertSame(self::T + 5, $due[0]['end']);
        self::assertCount(10, $due[0]['samples']);
    }

    public function testDistinctAccountsWithoutKeepingThem(): void
    {
        $store = new MemoryStore();
        $signals = new SignalAggregator($store);
        foreach (['alice', 'bob', 'alice', 'carole'] as $account) {
            $signals->record('auth_failure', '45.146.164.110', ['path' => '/connexion'], self::T, $account);
        }

        self::assertStringNotContainsString('alice', (string) json_encode($store->get('signals')));
        self::assertSame(3, $signals->collect(self::T + 60)[0]['accounts']);
    }

    public function testWithoutSharedStorageEachOccurrenceLeavesAlone(): void
    {
        $due = (new SignalAggregator(new MemoryStore(false)))->record('not_found', '45.146.164.110', ['path' => '/.env'], self::T, null);

        self::assertCount(1, $due);
        self::assertSame(1, $due[0]['count']);
        self::assertSame(self::T, $due[0]['start']);
    }

    public function testLockedFileSharedBetweenProcesses(): void
    {
        $dir = sys_get_temp_dir().'/ee-test-'.bin2hex(random_bytes(4));
        try {
            (new SignalAggregator(new FileStore($dir, 'site')))->record('not_found', '45.146.164.110', ['path' => '/a'], self::T);
            (new SignalAggregator(new FileStore($dir, 'site')))->record('not_found', '45.146.164.110', ['path' => '/b'], self::T);
            $windows = (new SignalAggregator(new FileStore($dir, 'site')))->collect(self::T + 60);

            self::assertSame(2, $windows[0]['count']);
            self::assertSame('0700', substr(sprintf('%o', fileperms($dir.'/error-explorer-site')), -4));
            self::assertSame('0600', substr(sprintf('%o', fileperms($dir.'/error-explorer-site/signals.json')), -4));
        } finally {
            array_map('unlink', glob($dir.'/error-explorer-site/*') ?: []);
            @rmdir($dir.'/error-explorer-site');
            @rmdir($dir);
        }
    }
}
