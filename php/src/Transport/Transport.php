<?php

declare(strict_types=1);

namespace ErrorExplorer\Transport;

/**
 * Une requête HTTP vers `ingest.`. Ne lève jamais d'exception : une panne réseau rend un statut 0.
 */
interface Transport
{
    /** @param array<string, string> $headers */
    public function request(string $method, string $url, array $headers, string $body): Response;
}
