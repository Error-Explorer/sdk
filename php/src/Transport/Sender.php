<?php

declare(strict_types=1);

namespace ErrorExplorer\Transport;

use ErrorExplorer\Options;
use ErrorExplorer\Storage\Store;
use ErrorExplorer\Support\Clock;

/**
 * Envoi signé des lots (§3.2, §4.1) et suite donnée aux réponses (§7).
 *
 * La suspension est gardée dans la mémoire partagée : en PHP-FPM, chaque requête est un nouveau processus, et
 * « suspendre jusqu'au redémarrage » n'aurait aucun effet sans elle.
 * - clé refusée (401) : 10 minutes, le temps de corriger la configuration ;
 * - limite de débit (429) : la durée de `Retry-After` ;
 * - serveur injoignable ou en panne (délai, 5xx), dès le deuxième échec de suite : 30 s, doublées à chaque
 *   nouvel échec jusqu'à 10 minutes.
 *   Sans cette coupure, chaque requête du site attendrait jusqu'à 11 s une réponse qui ne viendra pas.
 *
 * @internal
 */
final class Sender
{
    public const MAX_EVENTS = 100;
    public const MAX_BODY = 1000000;
    private const COMPRESS_FROM = 1024;
    private const UNAUTHORIZED_PAUSE = 600;
    private const OUTAGE_PAUSE = 30;
    private const MAX_PAUSE = 600;
    private const STATE_KEY = 'sending';

    private Options $options;
    private Transport $transport;
    private Store $store;
    private Clock $clock;
    /** @var callable(string): void */
    private $log;
    private float $suspendedUntil = 0.0;
    /** @var array<string, true> */
    private array $logged = [];

    /** @param callable(string): void $log */
    public function __construct(Options $options, Transport $transport, Store $store, Clock $clock, callable $log)
    {
        $this->options = $options;
        $this->transport = $transport;
        $this->store = $store;
        $this->clock = $clock;
        $this->log = $log;
    }

    public function isSuspended(): bool
    {
        $now = $this->clock->now();
        if ($this->suspendedUntil > $now) {
            return true;
        }
        $state = $this->store->get(self::STATE_KEY);
        $until = \is_array($state) && isset($state['until']) && \is_numeric($state['until']) ? (float) $state['until'] : 0.0;
        if ($until > $now) {
            $this->suspendedUntil = $until;

            return true;
        }

        return false;
    }

    /**
     * Envoie les événements par lots de 100 et de moins de 1 Mo.
     *
     * @param list<array<string, mixed>> $events
     *
     * @return list<array<string, mixed>> événements à renvoyer plus tard (panne, délai, limite de débit)
     */
    public function send(array $events): array
    {
        $retry = [];
        foreach (array_chunk($events, self::MAX_EVENTS) as $batch) {
            if ($this->isSuspended()) {
                array_push($retry, ...$batch);
                continue;
            }
            array_push($retry, ...$this->post($batch));
        }

        return $retry;
    }

    /** Liste de blocage (§5.1). Rend null si les envois sont suspendus. */
    public function get(string $path, ?string $etag): ?Response
    {
        if ($this->isSuspended()) {
            return null;
        }
        $headers = null === $etag ? [] : ['If-None-Match' => $etag];
        $response = $this->transport->request('GET', $this->options->endpoint.$path, $headers + $this->sign('GET', $path, ''), '');
        $this->afterResponse($response);

        return $response;
    }

    /**
     * Signature HMAC-SHA256 de la chaîne canonique (§3.2).
     *
     * @return array<string, string>
     */
    public function sign(string $method, string $path, string $body): array
    {
        $timestamp = (string) (int) $this->clock->now();
        $canonical = $timestamp."\n".$method."\n".$this->canonicalPath($path)."\n".$body;

        return [
            'X-EE-Key' => $this->options->key,
            'X-EE-Timestamp' => $timestamp,
            'X-EE-Signature' => 'v1='.hash_hmac('sha256', $canonical, $this->options->secret),
        ];
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return list<array<string, mixed>>
     */
    private function post(array $events): array
    {
        $body = $this->encode($events);
        $compressed = false;
        if (\strlen($body) > self::COMPRESS_FROM && \function_exists('gzencode')) {
            $gzip = gzencode($body, 6);
            if (false !== $gzip) {
                $body = $gzip;
                $compressed = true;
            }
        }
        if (\strlen($body) > self::MAX_BODY) {
            return $this->split($events, 'lot de plus de 1 Mo');
        }
        $headers = ['Content-Type' => 'application/json'];
        if ($compressed) {
            $headers['Content-Encoding'] = 'gzip';
        }
        $response = $this->transport->request('POST', $this->options->endpoint.'/v1/events', $headers + $this->sign('POST', '/v1/events', $body), $body);
        $this->afterResponse($response);
        $status = $response->status;
        if ($status >= 200 && $status < 300) {
            $this->logRejected($response);

            return [];
        }
        if (413 === $status) {
            return $this->split($events, 'lot refusé pour sa taille');
        }
        if (0 === $status || $status >= 500 || 429 === $status) {
            return $events;
        }
        if (401 === $status) {
            // Déjà signalé par afterResponse.
            return [];
        }
        // 400, 403, 415 : un renvoi aurait la même réponse.
        $this->logOnce('refused-'.$status, sprintf('envoi refusé (%d) : %s', $status, substr($response->body, 0, 300)));

        return [];
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return list<array<string, mixed>>
     */
    private function split(array $events, string $reason): array
    {
        if (\count($events) <= 1) {
            $this->logOnce('too-large', 'événement abandonné : '.$reason);

            return [];
        }
        $half = intdiv(\count($events), 2);

        return array_merge($this->post(\array_slice($events, 0, $half)), $this->post(\array_slice($events, $half)));
    }

    private function afterResponse(Response $response): void
    {
        if (0 === $response->status || $response->status >= 500) {
            // Un premier échec isolé ne coupe rien (le renvoi d'une seconde peut passer) ; ensuite 30 s, doublées
            // à chaque échec jusqu'à 10 minutes.
            $failures = 0;
            $now = $this->clock->now();
            $this->store->update(self::STATE_KEY, static function (?array $state) use ($now, &$failures): array {
                $failures = 1 + (\is_array($state) && \is_int($state['failures'] ?? null) ? $state['failures'] : 0);
                $until = \is_array($state) && is_numeric($state['until'] ?? null) ? (float) $state['until'] : 0.0;
                $pause = $failures < 2 ? 0 : min(self::MAX_PAUSE, self::OUTAGE_PAUSE * 2 ** min(5, $failures - 2));

                return ['until' => max($until, $now + $pause), 'failures' => $failures];
            });
            if ($failures >= 2) {
                $this->suspendedUntil = max($this->suspendedUntil, $now + self::OUTAGE_PAUSE);
            }
            if ($failures >= 3) {
                $this->logOnce('outage', 'Error Explorer injoignable : envois suspendus quelques minutes.');
            }

            return;
        }
        if ($response->status < 400 && $this->hadFailures()) {
            $this->store->update(self::STATE_KEY, static function (): ?array {
                return null;
            });
        }
        if (401 === $response->status) {
            $this->suspend($this->clock->now() + self::UNAUTHORIZED_PAUSE);
            $this->logOnce('401', 'clé refusée par Error Explorer (401) : envois suspendus 10 minutes. Vérifiez la clé et le secret.');
        } elseif (429 === $response->status) {
            $after = $response->header('Retry-After');
            $this->suspend($this->clock->now() + (null !== $after && ctype_digit($after) ? min((int) $after, 3600) : 60));
        }
    }

    private function suspend(float $until): void
    {
        $this->suspendedUntil = max($this->suspendedUntil, $until);
        $this->store->update(self::STATE_KEY, static function (?array $state) use ($until): array {
            $current = \is_array($state) && isset($state['until']) && \is_numeric($state['until']) ? (float) $state['until'] : 0.0;

            return ['until' => max($current, $until)] + (\is_array($state) ? $state : []);
        });
    }

    private function hadFailures(): bool
    {
        $state = $this->store->get(self::STATE_KEY);

        return \is_array($state) && isset($state['failures']);
    }

    /**
     * Les tables du protocole sont des objets JSON : `?0=x` donnerait sinon `["x"]`, refusé par le schéma
     * (et l'événement avec), y compris après un aller-retour par le stockage partagé.
     *
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private static function shape(array $event): array
    {
        foreach (['tags', 'user', 'extra', 'contexts'] as $field) {
            if (\is_array($event[$field] ?? null)) {
                $event[$field] = (object) $event[$field];
            }
        }
        if (\is_array($event['request'] ?? null)) {
            foreach (['query', 'headers'] as $field) {
                if (\is_array($event['request'][$field] ?? null)) {
                    $event['request'][$field] = (object) $event['request'][$field];
                }
            }
        }
        foreach (['samples', 'breadcrumbs'] as $list) {
            if (!\is_array($event[$list] ?? null)) {
                continue;
            }
            foreach ($event[$list] as $i => $item) {
                $field = 'samples' === $list ? 'query' : 'data';
                if (\is_array($item) && \is_array($item[$field] ?? null)) {
                    $item[$field] = (object) $item[$field];
                    $event[$list][$i] = $item;
                }
            }
        }

        return $event;
    }

    /** @param list<array<string, mixed>> $events */
    private function encode(array $events): string
    {
        $envelope = [
            'v' => 1,
            'sent_at' => Clock::format($this->clock->now()),
            'sdk' => ['name' => $this->options->sdkName, 'version' => $this->options->sdkVersion],
            'events' => array_map([self::class, 'shape'], $events),
        ];
        if ([] !== $this->options->integrations) {
            $envelope['sdk']['integrations'] = \array_slice($this->options->integrations, 0, 30);
        }
        $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRESERVE_ZERO_FRACTION;
        $json = json_encode($envelope, $flags);
        if (false === $json) {
            $json = (string) json_encode($envelope, $flags | \JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        return $json;
    }

    private function logRejected(Response $response): void
    {
        $body = json_decode($response->body, true);
        if (\is_array($body) && isset($body['rejected']) && \is_array($body['rejected']) && [] !== $body['rejected']) {
            $this->logOnce('rejected', 'événements rejetés par Error Explorer : '.substr((string) json_encode($body['rejected'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 500));
        }
    }

    private function canonicalPath(string $path): string
    {
        $base = parse_url($this->options->endpoint, \PHP_URL_PATH);

        return (\is_string($base) ? rtrim($base, '/') : '').$path;
    }

    public function logOnce(string $key, string $message): void
    {
        if (isset($this->logged[$key])) {
            return;
        }
        $this->logged[$key] = true;
        ($this->log)($message);
    }
}
