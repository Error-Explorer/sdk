<?php

declare(strict_types=1);

namespace ErrorExplorer\Event;

use ErrorExplorer\Options;
use ErrorExplorer\Scope;
use ErrorExplorer\Support\Clock;
use ErrorExplorer\Support\Text;

/**
 * Construit les événements `error` (§4.3) et `security` (§4.4), filtrés (§6.1) et tronqués (§9).
 *
 * @internal
 */
final class EventFactory
{
    private const MAX_EXCEPTIONS = 10;
    private const MAX_MESSAGE = 10000;

    /** Noms affichés par PHP lui-même : le titre de l'erreur devient « Warning: Undefined variable $x ». */
    private const ERROR_NAMES = [
        \E_ERROR => ['Fatal error', 'fatal'],
        \E_PARSE => ['Parse error', 'fatal'],
        \E_CORE_ERROR => ['Core error', 'fatal'],
        \E_COMPILE_ERROR => ['Compile error', 'fatal'],
        \E_USER_ERROR => ['User error', 'error'],
        \E_RECOVERABLE_ERROR => ['Recoverable error', 'error'],
        \E_WARNING => ['Warning', 'warning'],
        \E_CORE_WARNING => ['Core warning', 'warning'],
        \E_COMPILE_WARNING => ['Compile warning', 'warning'],
        \E_USER_WARNING => ['User warning', 'warning'],
        \E_NOTICE => ['Notice', 'info'],
        \E_USER_NOTICE => ['User notice', 'info'],
        2048 => ['Strict standards', 'info'],
        \E_DEPRECATED => ['Deprecated', 'info'],
        \E_USER_DEPRECATED => ['User deprecated', 'info'],
    ];

    private Options $options;
    private Scrubber $scrubber;
    private Stacktrace $stacktrace;
    private Clock $clock;

    public function __construct(Options $options, Clock $clock)
    {
        $this->options = $options;
        $this->clock = $clock;
        $this->scrubber = new Scrubber($options->sensitiveKeys);
        $this->stacktrace = new Stacktrace($options->projectRoot, $options->inAppExclude, $options->contextLines);
    }

    public function scrubber(): Scrubber
    {
        return $this->scrubber;
    }

    public function stacktrace(): Stacktrace
    {
        return $this->stacktrace;
    }

    /** @return array<string, mixed> */
    public function fromThrowable(\Throwable $e, string $mechanism, bool $handled, Scope $scope, ?Request $request, string $level = 'error'): array
    {
        $exceptions = [];
        $seen = [];
        for ($current = $e; null !== $current && \count($exceptions) < self::MAX_EXCEPTIONS; $current = $current->getPrevious()) {
            $id = spl_object_id($current);
            if (isset($seen[$id])) {
                break;
            }
            $seen[$id] = true;
            $exceptions[] = $this->exception(\get_class($current), $current->getMessage(), $this->stacktrace->fromThrowable($current), $current === $e ? ['type' => $mechanism, 'handled' => $handled] : null);
        }

        return $this->error($level, null, $exceptions, $scope, $request);
    }

    /**
     * Erreur PHP (avertissement, notice, erreur fatale).
     *
     * @param array<int, array<string, mixed>> $trace null pour une erreur fatale, dont la pile est perdue
     *
     * @return array<string, mixed>
     */
    public function fromError(int $type, string $message, string $file, int $line, array $trace, string $mechanism, Scope $scope, ?Request $request): array
    {
        [$name, $level] = self::ERROR_NAMES[$type] ?? ['Error', 'error'];
        $frames = $this->stacktrace->build('' === $file ? null : $file, $line > 0 ? $line : null, $trace);
        $fatal = 'fatal' === $level;
        $exception = $this->exception($name, $message, $frames, ['type' => $mechanism, 'handled' => !$fatal]);

        return $this->error($level, null, [$exception], $scope, $request);
    }

    /** Niveaux PSR-3 ramenés à ceux du protocole ; un niveau inconnu devient `error`. */
    public static function level(string $level): string
    {
        $level = strtolower($level);
        $map = ['emergency' => 'fatal', 'alert' => 'fatal', 'critical' => 'fatal', 'warn' => 'warning', 'notice' => 'info'];

        return \in_array($level, ['fatal', 'error', 'warning', 'info', 'debug'], true) ? $level : ($map[$level] ?? 'error');
    }

    /** @return array<string, mixed> */
    public function fromMessage(string $message, string $level, Scope $scope, ?Request $request): array
    {
        return $this->error(self::level($level), '' === $message ? '(message vide)' : $message, [], $scope, $request);
    }

    /**
     * @param array{signal: string, ip: string, count: int, start: float, end: float, samples: list<array<string, mixed>>, paths: int, accounts: int} $window
     *
     * @return array<string, mixed>
     */
    public function security(array $window): array
    {
        $event = $this->common('security', $window['start']) + [
            'signal' => $window['signal'],
            'ip' => $window['ip'],
            'count' => max(1, min(1000000, $window['count'])),
            'window' => ['start' => Clock::format($window['start']), 'end' => Clock::format($window['end'])],
            'samples' => \array_slice($window['samples'], 0, 10),
            'source' => 'live',
        ];
        if ($window['paths'] > 0) {
            $event['distinct_paths'] = $window['paths'];
        }
        if ($window['accounts'] > 0) {
            $event['distinct_accounts'] = $window['accounts'];
        }

        return $event;
    }

    /**
     * Exemple d'un signal (§4.4) : la requête en cours, sans le corps, la requête filtrée.
     *
     * @return array<string, mixed>
     */
    public function sample(?Request $request, ?int $status): array
    {
        $sample = [
            'at' => Clock::format($this->clock->now()),
            'method' => null === $request ? 'GET' : $request->method(),
            'path' => null === $request ? '/' : $request->path(),
        ];
        $query = null === $request ? [] : Request::flatMap($this->scrubber->scrub($request->rawQuery()));
        if ([] !== $query) {
            $sample['query'] = $query;
        }
        if (null !== $status && $status >= 100 && $status <= 599) {
            $sample['status'] = $status;
        }
        $agent = null === $request ? null : $request->userAgent();
        if (null !== $agent) {
            $sample['user_agent'] = $agent;
        }

        return $sample;
    }

    /** @return array<string, mixed> */
    private function common(string $type, float $time): array
    {
        $event = [
            'type' => $type,
            'event_id' => self::eventId(),
            'timestamp' => Clock::format($time),
            'environment' => $this->options->environment,
        ];
        if (null !== $this->options->release) {
            $event['release'] = $this->options->release;
        }
        if (null !== $this->options->commit) {
            $event['commit'] = $this->options->commit;
        }
        if (null !== $this->options->serverName) {
            $event['server_name'] = $this->options->serverName;
        }

        return $event;
    }

    /**
     * @param list<array<string, mixed>> $frames
     * @param array{type: string, handled: bool}|null $mechanism
     *
     * @return array<string, mixed>
     */
    private function exception(string $type, string $value, array $frames, ?array $mechanism): array
    {
        $exception = ['type' => Text::cut($type, 300)];
        if ('' !== $value) {
            $exception['value'] = Text::cut($value, self::MAX_MESSAGE);
        }
        if (null !== $mechanism) {
            $exception['mechanism'] = ['type' => substr($mechanism['type'], 0, 64), 'handled' => $mechanism['handled']];
        }
        $exception['stacktrace'] = ['frames' => $frames];

        return $exception;
    }

    /**
     * @param list<array<string, mixed>> $exceptions
     *
     * @return array<string, mixed>
     */
    private function error(string $level, ?string $message, array $exceptions, Scope $scope, ?Request $request): array
    {
        $event = $this->common('error', $this->clock->now()) + ['level' => $level, 'platform' => 'php'];
        if (null !== $message) {
            $event['message'] = Text::cut($message, self::MAX_MESSAGE);
        }
        if ([] !== $exceptions) {
            $event['exceptions'] = $exceptions;
        }
        if (null !== $request) {
            $event['request'] = $this->request($request);
        }
        $user = $scope->user();
        if (!$this->options->sendPii) {
            $user = array_intersect_key($user, ['id' => true]);
        }
        if ([] !== $user) {
            $event['user'] = $user;
        }
        $contexts = ['runtime' => ['name' => 'php', 'version' => \PHP_VERSION, 'sapi' => \PHP_SAPI], 'os' => ['name' => \PHP_OS_FAMILY]] + $scope->contexts();
        $event['contexts'] = Normalizer::object($this->scrubber->scrub(Normalizer::tree($contexts, 20), ['session']));
        $breadcrumbs = [];
        foreach ($scope->breadcrumbs() as $crumb) {
            if (isset($crumb['data']) && \is_array($crumb['data'])) {
                $crumb['data'] = Normalizer::object($this->scrubber->scrub(Normalizer::tree($crumb['data'])));
            }
            $breadcrumbs[] = $crumb;
        }
        if ([] !== $breadcrumbs) {
            $event['breadcrumbs'] = $breadcrumbs;
        }
        if ([] !== $scope->tags()) {
            $tags = [];
            // Un tag « 0 » devient une clé entière en PHP.
            foreach ($scope->tags() as $name => $value) {
                $tags[$name] = $this->scrubber->isSensitive((string) $name) ? Scrubber::FILTERED : $value;
            }
            $event['tags'] = $tags;
        }
        if ([] !== $scope->extra()) {
            $event['extra'] = Normalizer::object($this->scrubber->scrub(Normalizer::tree($scope->extra())));
        }
        $fingerprint = self::fingerprint($scope->fingerprint());
        if (null !== $fingerprint) {
            $event['fingerprint'] = $fingerprint;
        }

        return $event;
    }

    /** @return array<string, mixed> */
    private function request(Request $request): array
    {
        $context = [
            'method' => $request->method(),
            'url' => Text::cut($this->scrubber->scrubUrl($request->url()), 4000),
        ];
        // Filtrée avant d'être aplatie : `?user[password]=…` ne doit pas partir encodé dans `user`.
        $query = Request::flatMap($this->scrubber->scrub($request->rawQuery()));
        if ([] !== $query) {
            $context['query'] = $query;
        }
        $headers = [];
        foreach ($this->scrubber->scrub($request->headers()) as $name => $value) {
            if (!$this->scrubber->isDroppedHeader((string) $name)) {
                $headers[$name] = $value;
            }
        }
        if ([] !== $headers) {
            $context['headers'] = $headers;
        }
        $ip = $request->clientIp();
        if (null !== $ip) {
            $context['ip'] = $ip;
        }

        return $context;
    }

    /**
     * @param list<string>|null $fingerprint
     *
     * @return list<string>|null
     */
    private static function fingerprint(?array $fingerprint): ?array
    {
        $parts = [];
        foreach ($fingerprint ?? [] as $part) {
            if ('' !== $part && \count($parts) < 10) {
                $parts[] = Text::cut($part, 200);
            }
        }

        return [] === $parts ? null : $parts;
    }

    /** UUID v4 sans tirets, en minuscules (§4.2). */
    public static function eventId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return bin2hex($bytes);
    }
}
