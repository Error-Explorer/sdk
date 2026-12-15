<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Event\Stacktrace;
use ErrorExplorer\Security\Blocklist;
use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Tests\Support\Factory;
use ErrorExplorer\Tests\Support\FakeClock;
use ErrorExplorer\Tests\Support\FakeTransport;
use ErrorExplorer\Transport\Response;
use ErrorExplorer\Transport\Sender;
use PHPUnit\Framework\TestCase;

/** Points de la relecture du 2026-12-16. */
final class ReviewRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        Factory::$logs = [];
    }

    public function testKeysWithDashesOrCamelCaseAreFiltered(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport, Factory::request(['HTTP_X_API_KEY' => 'secret-1', 'REQUEST_URI' => '/?api-key=secret-2'], ['api-key' => 'secret-2', 'apiKey' => 'secret-3']), ['blocklist' => false]);
        $client->captureMessage('x');
        $client->finish();
        $request = $transport->events()[0]['request'];

        self::assertSame('[Filtered]', $request['headers']['X-Api-Key']);
        self::assertSame(['api-key' => '[Filtered]', 'apiKey' => '[Filtered]'], $request['query']);
        self::assertSame('https://boulangerie-martin.fr/?api-key=[Filtered]', $request['url']);
    }

    public function testNestedQueryIsFilteredBeforeBeingFlattened(): void
    {
        $transport = new FakeTransport();
        $request = Factory::request([], ['user' => ['email' => 'a@b.c', 'password' => 'hunter2'], 'oauth' => ['access_token' => 'x']]);
        $client = Factory::client($transport, $request, ['blocklist' => false]);
        $client->captureMessage('x');
        $client->signal('not_found', 404);
        $client->finish();
        $body = (string) json_encode($transport->events());

        self::assertStringNotContainsString('hunter2', $body);
        self::assertStringNotContainsString('"x"', (string) json_encode($transport->events()[0]['request']['query']));
        self::assertSame('{"email":"a@b.c","password":"[Filtered]"}', $transport->events()[0]['request']['query']['user']);
    }

    public function testNumericKeysStayJsonObjects(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport, Factory::request([], ['x', 'y']), ['storage' => 'none', 'blocklist' => false], new MemoryStore(false));
        $client->scope()->setTag('0', 'zéro');
        $client->captureMessage('x');
        $client->signal('not_found', 404);
        $client->finish();
        $body = (string) json_encode($transport->envelope(), \JSON_UNESCAPED_UNICODE);
        $raw = $transport->requests[0]['body'];
        $raw = 'gzip' === ($transport->requests[0]['headers']['Content-Encoding'] ?? null) ? (string) gzdecode($raw) : $raw;

        self::assertStringContainsString('"query":{"0":"x","1":"y"}', $raw);
        self::assertStringContainsString('"tags":{"0":"zéro"}', $raw);
        self::assertCount(2, $transport->events());
        self::assertStringNotContainsString('"query":[', $raw);
        self::assertNotSame('', $body);
    }

    public function testJsonSerializableValuesAreFilteredAfterSerialization(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport);
        $client->scope()->setExtra('client', new class() implements \JsonSerializable {
            /** @return array<string, string> */
            public function jsonSerialize(): array
            {
                return ['nom' => 'Martin', 'remember_token' => 'abc'];
            }
        });
        $client->captureMessage('x');

        self::assertSame(['nom' => 'Martin', 'remember_token' => '[Filtered]'], $transport->events()[0]['extra']['client']);
    }

    public function testPsrLevelsAreMapped(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport);
        foreach (['critical', 'notice', 'warn', 'n/importe'] as $level) {
            $client->captureMessage('x', $level);
        }

        self::assertSame(['fatal', 'info', 'warning', 'error'], array_column($transport->events(), 'level'));
    }

    public function testSameErrorOnceAcrossProcesses(): void
    {
        $transport = new FakeTransport();
        $store = new MemoryStore();
        $clock = new FakeClock();
        foreach ([1, 2, 3] as $visit) {
            Factory::client($transport, null, [], $store, $clock)->captureError(\E_NOTICE, 'Undefined index: prix', '/srv/app/panier.php', 12, [], 'error_handler');
        }
        $clock->time += 61;
        Factory::client($transport, null, [], $store, $clock)->captureError(\E_NOTICE, 'Undefined index: prix', '/srv/app/panier.php', 12, [], 'error_handler');

        self::assertCount(2, $transport->events());
    }

    public function testDeepRecursionKeepsTheRightFunctionNames(): void
    {
        $trace = [];
        for ($i = 1; $i <= 1000; ++$i) {
            $trace[] = ['file' => '/srv/app/f'.$i.'.php', 'line' => $i, 'function' => 'g'.$i];
        }
        $frames = (new Stacktrace('/srv/app', [], 0))->build('/srv/app/f0.php', 1, $trace);

        self::assertCount(100, $frames);
        self::assertSame(['f49.php', 'g50'], [$frames[49]['filename'], $frames[49]['function']]);
        self::assertSame(['f951.php', 'g952'], [$frames[50]['filename'], $frames[50]['function']]);
    }

    public function testProxyWithoutTrustedProxiesIsReported(): void
    {
        $client = Factory::client(new FakeTransport(), Factory::request(['HTTP_X_FORWARDED_FOR' => '203.0.113.9']), ['blocklist' => false]);
        $client->finish();

        self::assertStringContainsString('trusted_proxies', Factory::$logs[0] ?? '');
    }

    public function testBlocklistVersionCannotInjectHeaders(): void
    {
        $transport = (new FakeTransport())->willRespond(new Response(200, [], (string) json_encode(['v' => 1, 'version' => "bl\r\nX-Injecte: 1", 'refresh_after' => 60, 'entries' => []])), new Response(304));
        $store = new MemoryStore();
        $clock = new FakeClock();
        $sender = new Sender(Factory::options(), $transport, $store, $clock, static function (): void {
        });
        (new Blocklist($store))->refresh($sender, $clock->now());
        $clock->time += 61;
        (new Blocklist($store))->refresh($sender, $clock->now());

        self::assertArrayNotHasKey('If-None-Match', $transport->requests[1]['headers']);
    }
}
