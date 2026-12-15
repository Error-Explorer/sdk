<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Tests\Support\Factory;
use ErrorExplorer\Tests\Support\FakeClock;
use ErrorExplorer\Tests\Support\FakeTransport;
use ErrorExplorer\Transport\Response;
use ErrorExplorer\Transport\Sender;
use PHPUnit\Framework\TestCase;

final class SenderTest extends TestCase
{
    private FakeTransport $transport;
    private MemoryStore $store;
    private FakeClock $clock;
    /** @var list<string> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->store = new MemoryStore();
        $this->clock = new FakeClock();
    }

    public function testSignsTheExactBodySent(): void
    {
        $this->sender()->send([self::event()]);
        $request = $this->transport->requests[0];

        self::assertSame('https://ingest.test/v1/events', $request['url']);
        self::assertSame(Factory::KEY, $request['headers']['X-EE-Key']);
        self::assertSame('1797220800', $request['headers']['X-EE-Timestamp']);
        $canonical = "1797220800\nPOST\n/v1/events\n".$request['body'];
        self::assertSame('v1='.hash_hmac('sha256', $canonical, Factory::SECRET), $request['headers']['X-EE-Signature']);
        self::assertArrayNotHasKey('Content-Encoding', $request['headers']);
        $envelope = $this->transport->envelope();
        self::assertSame(1, $envelope['v']);
        self::assertSame('2026-12-14T04:00:00.250Z', $envelope['sent_at']);
        self::assertSame(['name' => 'error-explorer/php', 'version' => '0.1.0'], $envelope['sdk']);
    }

    public function testEndpointPathIsPartOfTheSignedPath(): void
    {
        $this->sender(['endpoint' => 'https://proxy.test/ingest/'])->send([self::event()]);
        $request = $this->transport->requests[0];

        self::assertSame('https://proxy.test/ingest/v1/events', $request['url']);
        self::assertSame('v1='.hash_hmac('sha256', "1797220800\nPOST\n/ingest/v1/events\n".$request['body'], Factory::SECRET), $request['headers']['X-EE-Signature']);
    }

    public function testLargeBodiesAreCompressedAndSignedCompressed(): void
    {
        $event = self::event() + ['extra' => ['texte' => str_repeat('pain au chocolat ', 200)]];
        $this->sender()->send([$event]);
        $request = $this->transport->requests[0];

        self::assertSame('gzip', $request['headers']['Content-Encoding']);
        self::assertSame('v1='.hash_hmac('sha256', "1797220800\nPOST\n/v1/events\n".$request['body'], Factory::SECRET), $request['headers']['X-EE-Signature']);
        self::assertSame($event['event_id'], $this->transport->envelope()['events'][0]['event_id']);
    }

    public function testBatchesOfAHundred(): void
    {
        $events = [];
        for ($i = 0; $i < 230; ++$i) {
            $events[] = self::event();
        }
        $this->sender()->send($events);

        self::assertCount(3, $this->transport->requests);
        self::assertCount(100, $this->transport->envelope(0)['events']);
        self::assertCount(30, $this->transport->envelope(2)['events']);
    }

    public function testTooLargeIsSplitInTwo(): void
    {
        $this->transport->willRespond(new Response(413));
        $retry = $this->sender()->send([self::event(), self::event(), self::event()]);

        self::assertSame([], $retry);
        self::assertCount(3, $this->transport->requests);
        self::assertCount(1, $this->transport->envelope(1)['events']);
        self::assertCount(2, $this->transport->envelope(2)['events']);
    }

    public function testFailuresAreReturnedForRetry(): void
    {
        $this->transport->willRespond(new Response(503), new Response(0));
        $sender = $this->sender();

        self::assertCount(1, $sender->send([self::event()]));
        self::assertCount(1, $sender->send([self::event()]));
    }

    public function testRefusalsAreNotRetriedAndLoggedOnce(): void
    {
        $this->transport->willRespond(new Response(400, [], '{"errors":[]}'), new Response(400, [], '{"errors":[]}'));
        $sender = $this->sender();

        $sender->send([self::event()]);
        $retry = $sender->send([self::event()]);

        self::assertCount(0, $retry);
        self::assertCount(2, $this->transport->requests);
        self::assertCount(1, $this->logs);
    }

    public function testUnauthorizedSuspendsSendingAcrossProcesses(): void
    {
        $this->transport->willRespond(new Response(401));
        $this->sender()->send([self::event()]);

        // Une autre requête PHP, même mémoire partagée : rien ne part pendant 10 minutes.
        $other = $this->sender();
        self::assertTrue($other->isSuspended());
        self::assertCount(1, $other->send([self::event()]));
        self::assertCount(1, $this->transport->requests);
        $this->clock->time += 601;
        self::assertFalse($other->isSuspended());
        self::assertStringContainsString('401', $this->logs[0]);
    }

    public function testRateLimitSuspendsForRetryAfter(): void
    {
        $this->transport->willRespond(new Response(429, ['Retry-After' => '30']));
        $sender = $this->sender();

        self::assertCount(1, $sender->send([self::event()]));
        self::assertTrue($sender->isSuspended());
        $this->clock->time += 31;
        self::assertFalse($sender->isSuspended());
    }

    /** @param array<string, mixed> $options */
    private function sender(array $options = []): Sender
    {
        return new Sender(Factory::options($options), $this->transport, $this->store, $this->clock, function (string $message): void {
            $this->logs[] = $message;
        });
    }

    /** @return array<string, mixed> */
    private static function event(): array
    {
        return ['type' => 'error', 'event_id' => bin2hex(random_bytes(16)), 'timestamp' => '2026-12-14T02:40:00.000Z', 'level' => 'error', 'platform' => 'php', 'message' => 'Four en panne'];
    }
}
