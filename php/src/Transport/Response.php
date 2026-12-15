<?php

declare(strict_types=1);

namespace ErrorExplorer\Transport;

final class Response
{
    /** 0 : pas de réponse (connexion impossible, délai dépassé). */
    public int $status;
    /** @var array<string, string> noms en minuscules */
    public array $headers;
    public string $body;

    /** @param array<string, string> $headers */
    public function __construct(int $status, array $headers = [], string $body = '')
    {
        $this->status = $status;
        $this->headers = array_change_key_case($headers, \CASE_LOWER);
        $this->body = $body;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
