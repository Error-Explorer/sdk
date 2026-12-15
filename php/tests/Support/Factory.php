<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Support;

use ErrorExplorer\Client;
use ErrorExplorer\Event\Request;
use ErrorExplorer\Options;
use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Storage\Store;

final class Factory
{
    public const KEY = 'eek_TestCle000000000000000';
    public const SECRET = 'ees_TestSecret000000000000000000000000000000000';

    /**
     * @param array<string, mixed> $options
     */
    public static function options(array $options = []): Options
    {
        return Options::fromArray($options + [
            'key' => self::KEY,
            'secret' => self::SECRET,
            'endpoint' => 'https://ingest.test',
            'release' => 'boutique@2.3.1',
            'server_name' => 'web-1',
            'project_root' => \dirname(__DIR__, 2),
            'logger' => static function (string $message): void {
                Factory::$logs[] = $message;
            },
        ]);
    }

    /** @var list<string> */
    public static array $logs = [];

    /**
     * @param array<string, mixed> $server
     * @param array<mixed>         $query
     * @param list<string>         $trustedProxies
     */
    public static function request(array $server = [], array $query = [], array $trustedProxies = [], string $forwardedHeader = 'x-forwarded-for'): Request
    {
        return new Request($server + [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/produits?id=12',
            'HTTP_HOST' => 'boulangerie-martin.fr',
            'HTTPS' => 'on',
            'REMOTE_ADDR' => '45.146.164.110',
            'HTTP_USER_AGENT' => 'Mozilla/5.0',
        ], $query, $trustedProxies, $forwardedHeader);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function client(FakeTransport $transport, ?Request $request = null, array $options = [], ?Store $store = null, ?FakeClock $clock = null): Client
    {
        return new Client(self::options($options), $transport, $store ?? new MemoryStore(), $clock ?? new FakeClock(), $request, null !== $request);
    }
}
