<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony\Tests;

use ErrorExplorer\Transport\Response;
use ErrorExplorer\Transport\Transport;

/** Garde les envois au lieu de les faire. */
final class FakeTransport implements Transport
{
    /** @var list<array<string, mixed>> */
    public array $events = [];

    public function request(string $method, string $url, array $headers, string $body): Response
    {
        if ('POST' === $method) {
            $raw = 'gzip' === ($headers['Content-Encoding'] ?? null) ? (string) gzdecode($body) : $body;
            $batch = json_decode($raw, true);
            foreach (\is_array($batch) && \is_array($batch['events'] ?? null) ? $batch['events'] : [] as $event) {
                $this->events[] = $event;
            }
        }

        return new Response(202, [], '{"accepted":1}');
    }
}
