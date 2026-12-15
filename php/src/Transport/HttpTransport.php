<?php

declare(strict_types=1);

namespace ErrorExplorer\Transport;

/**
 * cURL quand l'extension est là, sinon les flux HTTP de PHP. Délais du §8 : 2 s pour se connecter, 5 s en tout.
 *
 * @internal
 */
final class HttpTransport implements Transport
{
    private const MAX_BODY = 4194304;

    private float $connectTimeout;
    private float $timeout;
    private string $userAgent;

    public function __construct(float $connectTimeout, float $timeout, string $userAgent)
    {
        $this->connectTimeout = $connectTimeout;
        $this->timeout = $timeout;
        $this->userAgent = $userAgent;
    }

    public function request(string $method, string $url, array $headers, string $body): Response
    {
        $headers['User-Agent'] = $this->userAgent;
        try {
            return \function_exists('curl_init') ? $this->curl($method, $url, $headers, $body) : $this->stream($method, $url, $headers, $body);
        } catch (\Throwable $e) {
            return new Response(0);
        }
    }

    /** @param array<string, string> $headers */
    private function curl(string $method, string $url, array $headers, string $body): Response
    {
        $method = '' === $method ? 'GET' : strtoupper($method);
        $handle = curl_init($url);
        if (false === $handle) {
            return new Response(0);
        }
        $received = [];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        // « Expect: 100-continue » ajouterait un aller-retour pour les corps de plus de 1 Ko.
        $lines[] = 'Expect:';
        curl_setopt_array($handle, [
            \CURLOPT_CUSTOMREQUEST => $method,
            \CURLOPT_HTTPHEADER => $lines,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->connectTimeout * 1000),
            \CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
            \CURLOPT_NOSIGNAL => true,
            \CURLOPT_PROTOCOLS => \CURLPROTO_HTTPS | \CURLPROTO_HTTP,
            \CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (isset($parts[1])) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return \strlen($line);
            },
        ]);
        if ('GET' !== $method) {
            curl_setopt($handle, \CURLOPT_POSTFIELDS, $body);
        }
        $result = curl_exec($handle);
        $status = (int) curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);
        if (\PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }
        if (!\is_string($result)) {
            return new Response(0);
        }

        /** @var array<string, string> $received */
        return new Response($status, $received, substr($result, 0, self::MAX_BODY));
    }

    /** @param array<string, string> $headers */
    private function stream(string $method, string $url, array $headers, string $body): Response
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines),
                'content' => 'GET' === $method ? '' : $body,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'protocol_version' => 1.1,
            ],
        ]);
        $http_response_header = [];
        $result = @file_get_contents($url, false, $context, 0, self::MAX_BODY);
        $status = 0;
        $received = [];
        foreach ($http_response_header as $line) {
            if (1 === preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
                $status = (int) $match[1];
                $received = [];
            } elseif (false !== strpos($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower(trim($name))] = trim($value);
            }
        }

        return new Response(false === $result ? 0 : $status, $received, false === $result ? '' : $result);
    }
}
