<?php

declare(strict_types=1);

namespace ErrorExplorer\Event;

use ErrorExplorer\Support\Text;

/**
 * Filtre des données sensibles (§6.1), identique au second filet du serveur (§6.2).
 *
 * @internal
 */
final class Scrubber
{
    public const FILTERED = '[Filtered]';

    private const KEYS = ['password', 'passwd', 'pwd', 'secret', 'token', 'api_key', 'apikey', 'auth', 'authorization', 'cookie', 'session', 'csrf', 'credit', 'card', 'iban', 'cvv'];

    /**
     * En-têtes jamais envoyés, même filtrés (§6.1), et ceux qui recopient l'adresse du visiteur : elle est déjà
     * dans `request.ip`, et le serveur ne les conserve pas.
     */
    private const DROPPED_HEADERS = ['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'x-forwarded-for', 'x-real-ip', 'forwarded', 'true-client-ip', 'cf-connecting-ip', 'x-client-ip'];

    /** Clés dont la valeur est une adresse (fil d'Ariane, Referer…), filtrée comme `request.url`. */
    private const URL_KEYS = ['url', 'referer', 'referrer', 'href', 'location', 'from', 'to'];

    /** @var list<string> */
    private array $keys;

    /** @param list<string> $extraKeys complément de la configuration (`sensitive_keys`) */
    public function __construct(array $extraKeys = [])
    {
        $keys = self::KEYS;
        foreach ($extraKeys as $key) {
            if ('' !== trim($key)) {
                $keys[] = trim($key);
            }
        }
        $this->keys = array_values(array_unique(array_map([self::class, 'compact'], $keys)));
    }

    /**
     * Sans tenir compte de la casse ni des séparateurs : `X-Api-Key`, `api.key`, `apiKey` et `api_key` sont
     * le même mot.
     */
    public function isSensitive(string $key): bool
    {
        $key = self::compact($key);
        foreach ($this->keys as $word) {
            if ('' !== $word && Text::contains($key, $word)) {
                return true;
            }
        }

        return false;
    }

    private static function compact(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($key));
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $kept clés du premier niveau laissées telles quelles
     *
     * @return array<mixed>
     */
    public function scrub(array $data, array $kept = []): array
    {
        foreach ($data as $key => $value) {
            if (\is_string($key) && !\in_array($key, $kept, true) && $this->isSensitive($key)) {
                $data[$key] = self::FILTERED;
            } elseif (\is_string($key) && \is_string($value) && \in_array(strtolower($key), self::URL_KEYS, true)) {
                $data[$key] = $this->scrubUrl($value);
            } elseif (\is_array($value)) {
                $data[$key] = $this->scrub($value);
            }
        }

        return $data;
    }

    /** Identifiants de l'adresse, paramètres sensibles de la requête et du fragment. */
    public function scrubUrl(string $url): string
    {
        $url = preg_replace('#^([a-z][a-z0-9+.-]*://)[^/?\#]*@#i', '$1'.self::FILTERED.'@', $url) ?? $url;
        $hash = explode('#', $url, 2);
        $parts = explode('?', $hash[0], 2);

        return $parts[0]
            .(isset($parts[1]) ? '?'.$this->scrubPairs($parts[1]) : '')
            .(isset($hash[1]) ? '#'.$this->scrubPairs($hash[1]) : '');
    }

    public function isDroppedHeader(string $name): bool
    {
        $name = strtolower($name);

        return \in_array($name, self::DROPPED_HEADERS, true) || Text::startsWith($name, 'x-ee-');
    }

    private function scrubPairs(string $pairs): string
    {
        $scrubbed = [];
        foreach (explode('&', $pairs) as $pair) {
            $name = explode('=', $pair, 2)[0];
            $scrubbed[] = Text::contains($pair, '=') && $this->isSensitive(rawurldecode($name)) ? $name.'='.self::FILTERED : $pair;
        }

        return implode('&', $scrubbed);
    }
}
