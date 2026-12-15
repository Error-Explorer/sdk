<?php

declare(strict_types=1);

namespace ErrorExplorer\Event;

use ErrorExplorer\Support\IpAddress;
use ErrorExplorer\Support\Text;

/**
 * La requête HTTP en cours, lue dans $_SERVER et $_GET : adresse du client (§6.3) et contexte `request` (§4.5).
 * Le corps de la requête n'est jamais lu.
 *
 * @internal
 */
final class Request
{
    /** @var array<string, mixed> */
    private array $server;
    /** @var array<mixed> */
    private array $query;
    /** @var list<string> */
    private array $trustedProxies;
    private string $forwardedHeader;
    private bool $ipResolved = false;
    private ?string $ip = null;

    /**
     * @param array<string, mixed> $server
     * @param array<mixed>         $query
     * @param list<string>         $trustedProxies
     * @param string               $forwardedHeader `x-forwarded-for` ou `forwarded`
     */
    public function __construct(array $server, array $query, array $trustedProxies, string $forwardedHeader = 'x-forwarded-for')
    {
        $this->server = $server;
        $this->query = $query;
        $this->trustedProxies = $trustedProxies;
        $this->forwardedHeader = $forwardedHeader;
    }

    /** @param list<string> $trustedProxies */
    public static function fromGlobals(array $trustedProxies, string $forwardedHeader = 'x-forwarded-for'): ?self
    {
        if (\PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg' || !isset($_SERVER['REQUEST_METHOD'])) {
            return null;
        }

        $server = [];
        foreach ($_SERVER as $name => $value) {
            $server[(string) $name] = $value;
        }

        return new self($server, $_GET, $trustedProxies, $forwardedHeader);
    }

    public function method(): string
    {
        $method = strtoupper($this->string('REQUEST_METHOD') ?? 'GET');

        return 1 === preg_match('/^[A-Z]{3,10}$/', $method) ? $method : 'GET';
    }

    /** Chemin sans la requête. */
    public function path(): string
    {
        $uri = $this->string('REQUEST_URI') ?? '/';
        $path = explode('?', $uri, 2)[0];

        return '' === $path ? '/' : Text::cut($path, 2000);
    }

    public function url(): string
    {
        $https = $this->string('HTTPS');
        $scheme = null !== $https && '' !== $https && 'off' !== strtolower($https) ? 'https' : 'http';
        if ($this->fromTrustedProxy()) {
            $forwarded = strtolower(trim(explode(',', $this->string('HTTP_X_FORWARDED_PROTO') ?? '')[0]));
            if ('https' === $forwarded || 'http' === $forwarded) {
                $scheme = $forwarded;
            }
        }
        $host = $this->string('HTTP_HOST') ?? $this->string('SERVER_NAME') ?? 'localhost';
        if (1 !== preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $host)) {
            $host = 'localhost';
        }

        return $scheme.'://'.$host.($this->string('REQUEST_URI') ?? '/');
    }

    /** @return array<mixed> paramètres tels que reçus : à filtrer avant flatMap(), qui encode les sous-niveaux */
    public function rawQuery(): array
    {
        return $this->query;
    }

    /** @return array<string, string|list<string>> */
    public function query(): array
    {
        return self::flatMap($this->query);
    }

    /**
     * En-têtes reçus, sans valeur au-delà de 4 000 caractères.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        $headers = [];
        foreach ($this->server as $name => $value) {
            if (!\is_string($value)) {
                continue;
            }
            if (Text::startsWith($name, 'HTTP_')) {
                $name = substr($name, 5);
            } elseif (!\in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                continue;
            }
            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', $name))));
            $headers[$name] = Text::cut($value, 4000);
            if (\count($headers) >= 100) {
                break;
            }
        }

        return $headers;
    }

    public function userAgent(): ?string
    {
        $agent = $this->string('HTTP_USER_AGENT');

        return null === $agent || '' === $agent ? null : Text::cut($agent, 512);
    }

    /**
     * Adresse du client (§6.3) : celle de la connexion, sauf si elle appartient à un proxy de confiance ; on
     * lit alors X-Forwarded-For (ou Forwarded) de droite à gauche jusqu'à la première adresse hors proxys.
     */
    public function clientIp(): ?string
    {
        if ($this->ipResolved) {
            return $this->ip;
        }
        $this->ipResolved = true;
        $remote = IpAddress::normalize($this->string('REMOTE_ADDR') ?? '');
        $this->ip = $remote;
        if (null === $remote || !$this->isTrusted($remote)) {
            return $this->ip;
        }
        $chain = $this->forwardedChain();
        for ($i = \count($chain) - 1; $i >= 0; --$i) {
            $candidate = IpAddress::normalize($chain[$i]);
            if (null === $candidate) {
                // Entrée illisible : on s'arrête à la dernière adresse sûre plutôt que de deviner.
                break;
            }
            $this->ip = $candidate;
            if (!$this->isTrusted($candidate)) {
                break;
            }
        }

        return $this->ip;
    }

    public function hasForwardingHeaders(): bool
    {
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP'] as $header) {
            if (null !== $this->string($header) && '' !== $this->string($header)) {
                return true;
            }
        }

        return false;
    }

    private function fromTrustedProxy(): bool
    {
        $remote = IpAddress::normalize($this->string('REMOTE_ADDR') ?? '');

        return null !== $remote && $this->isTrusted($remote);
    }

    private function isTrusted(string $ip): bool
    {
        foreach ($this->trustedProxies as $range) {
            if (IpAddress::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Un seul en-tête, celui que posent les proxys de confiance : se rabattre sur l'autre laisserait passer celui
     * qu'un visiteur a forgé et que le proxy ne touche pas.
     *
     * @return list<string>
     */
    private function forwardedChain(): array
    {
        if ('x-forwarded-for' === $this->forwardedHeader) {
            $xff = $this->string('HTTP_X_FORWARDED_FOR');

            return null === $xff || '' === trim($xff) ? [] : array_map('trim', explode(',', $xff));
        }
        $forwarded = $this->string('HTTP_FORWARDED');
        if (null === $forwarded || '' === trim($forwarded)) {
            return [];
        }
        $chain = [];
        foreach (explode(',', $forwarded) as $element) {
            if (1 === preg_match('/(?:^|;)\s*for=("?)\[?([^\]";]+)\]?(?::\d+)?\1/i', $element, $match)) {
                $value = $match[2];
                // IPv4 suivie d'un port, sans crochets (« for="192.0.2.1:4711" »).
                if (1 === preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $value, $v4)) {
                    $value = $v4[1];
                }
                $chain[] = $value;
            } else {
                $chain[] = '';
            }
        }

        return $chain;
    }

    private function string(string $name): ?string
    {
        $value = $this->server[$name] ?? null;

        return \is_string($value) ? $value : null;
    }

    /**
     * Valeurs textuelles ou listes de textes (schéma `filteredMap`) : un niveau plus profond est encodé en JSON.
     *
     * @param array<mixed> $values
     *
     * @return array<string, string|list<string>>
     */
    public static function flatMap(array $values): array
    {
        $flat = [];
        foreach ($values as $name => $value) {
            if (\count($flat) >= 100) {
                break;
            }
            $name = Text::cut((string) $name, 200);
            if (\is_array($value)) {
                $list = [];
                foreach (\array_slice($value, 0, 100, true) as $item) {
                    $list[] = Text::cut(\is_scalar($item) || null === $item ? (string) $item : (string) json_encode($item, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR), 4000);
                }
                $flat[$name] = array_values($value) === $value ? $list : Text::cut((string) json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR), 4000);
            } elseif (\is_scalar($value) || null === $value) {
                $flat[$name] = Text::cut(\is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 4000);
            }
        }

        return $flat;
    }
}
