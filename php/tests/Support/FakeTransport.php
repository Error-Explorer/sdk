<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Support;

use ErrorExplorer\Transport\Response;
use ErrorExplorer\Transport\Transport;

final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];
    /** @var list<Response> */
    private array $responses = [];

    public function willRespond(Response ...$responses): self
    {
        array_push($this->responses, ...$responses);

        return $this;
    }

    public function request(string $method, string $url, array $headers, string $body): Response
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        return array_shift($this->responses) ?? new Response(202, [], '{"accepted":1,"duplicates":0,"rejected":[]}');
    }

    /** @return array<string, mixed> corps JSON décompressé de la requête $i */
    public function envelope(int $i = 0): array
    {
        $body = $this->requests[$i]['body'];
        if (($this->requests[$i]['headers']['Content-Encoding'] ?? null) === 'gzip') {
            $body = (string) gzdecode($body);
        }
        $data = json_decode($body, true);

        return \is_array($data) ? $data : [];
    }

    /** @return list<array<string, mixed>> tous les événements envoyés */
    public function events(): array
    {
        $events = [];
        foreach ($this->requests as $i => $request) {
            if ('POST' === $request['method']) {
                foreach ($this->envelope($i)['events'] ?? [] as $event) {
                    $events[] = $event;
                }
            }
        }

        return $events;
    }
}
