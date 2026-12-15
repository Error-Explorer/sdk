<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Security\Blocklist;
use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Tests\Support\Factory;
use ErrorExplorer\Tests\Support\FakeClock;
use ErrorExplorer\Tests\Support\FakeTransport;
use ErrorExplorer\Transport\Response;
use ErrorExplorer\Transport\Sender;
use PHPUnit\Framework\TestCase;

final class BlocklistTest extends TestCase
{
    private const LIST = '{"v":1,"version":"bl-7f3a9c","refresh_after":60,"entries":[{"ip":"45.146.164.110","until":"2026-12-21T02:40:00Z"},{"cidr":"203.0.113.0/24","until":null},{"ip":"198.51.100.7","until":"2026-12-01T00:00:00Z"},{"cidr":"10.0.0.0/8","until":null},{"ip":"2001:DB8::1","until":null}]}';

    private FakeTransport $transport;
    private MemoryStore $store;
    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->store = new MemoryStore();
        $this->clock = new FakeClock();
    }

    public function testNothingIsBlockedWithoutAList(): void
    {
        $list = new Blocklist($this->store);

        self::assertFalse($list->isBlocked('45.146.164.110', $this->clock->now()));
        self::assertTrue($list->isRefreshDue($this->clock->now()));
    }

    public function testFirstReadAndMatching(): void
    {
        $this->transport->willRespond(new Response(200, ['ETag' => '"bl-7f3a9c"'], self::LIST));
        (new Blocklist($this->store))->refresh($this->sender(), $this->clock->now());
        $list = new Blocklist($this->store);
        $now = $this->clock->now();

        self::assertSame('GET', $this->transport->requests[0]['method']);
        self::assertSame('v1='.hash_hmac('sha256', "1797220800\nGET\n/v1/blocklist\n", Factory::SECRET), $this->transport->requests[0]['headers']['X-EE-Signature']);
        self::assertTrue($list->isBlocked('45.146.164.110', $now));
        self::assertTrue($list->isBlocked('203.0.113.200', $now));
        self::assertTrue($list->isBlocked('2001:db8::1', $now));
        self::assertTrue($list->isBlocked('::ffff:45.146.164.110', $now));
        self::assertFalse($list->isBlocked('198.51.100.7', $now), 'blocage expiré');
        self::assertFalse($list->isBlocked('10.1.2.3', $now), 'jamais une adresse privée');
        self::assertFalse($list->isBlocked('192.0.2.1', $now));
        self::assertFalse($list->isRefreshDue($now));
        self::assertTrue($list->isRefreshDue($now + 60));
        self::assertFalse($list->isBlocked('45.146.164.110', (float) strtotime('2026-12-21T02:40:01Z')), 'fin du blocage');
    }

    public function testUnchangedListAndOutageKeepTheKnownList(): void
    {
        $this->transport->willRespond(new Response(200, [], self::LIST), new Response(304), new Response(503));
        (new Blocklist($this->store))->refresh($this->sender(), $this->clock->now());
        $this->clock->time += 60;
        (new Blocklist($this->store))->refresh($this->sender(), $this->clock->now());
        $this->clock->time += 60;
        (new Blocklist($this->store))->refresh($this->sender(), $this->clock->now());

        self::assertSame('"bl-7f3a9c"', $this->transport->requests[1]['headers']['If-None-Match']);
        self::assertTrue((new Blocklist($this->store))->isBlocked('45.146.164.110', $this->clock->now()));
        self::assertFalse((new Blocklist($this->store))->isRefreshDue($this->clock->now()));
    }

    public function testOneRefreshAtATime(): void
    {
        $this->store->update('blocklist-refresh', function (): array {
            return ['until' => $this->clock->now() + 30];
        });
        (new Blocklist($this->store))->refresh($this->sender(), $this->clock->now());

        self::assertSame([], $this->transport->requests);
    }

    private function sender(): Sender
    {
        return new Sender(Factory::options(), $this->transport, $this->store, $this->clock, static function (): void {
        });
    }
}
