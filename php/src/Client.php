<?php

declare(strict_types=1);

namespace ErrorExplorer;

use ErrorExplorer\Event\EventFactory;
use ErrorExplorer\Event\Request;
use ErrorExplorer\Security\Blocklist;
use ErrorExplorer\Security\SignalAggregator;
use ErrorExplorer\Storage\ApcuStore;
use ErrorExplorer\Storage\FileStore;
use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Storage\Store;
use ErrorExplorer\Support\Clock;
use ErrorExplorer\Transport\HttpTransport;
use ErrorExplorer\Transport\Sender;
use ErrorExplorer\Transport\Transport;

/**
 * Capture, file d'attente et envoi.
 *
 * - Requête web : les événements attendent la fin de la requête ; la connexion avec le visiteur est fermée
 *   avant l'envoi (§8). Une tentative, plus un renvoi après 1 s.
 * - Ligne de commande (workers, tâches planifiées) : envoi immédiat. Un lot qui échoue est renvoyé après 1, 2,
 *   4, 8 puis 16 s, au fil des captures suivantes et à l'arrêt ; au-delà de 100 événements ou 1 Mo en attente,
 *   les plus anciens sont abandonnés et leur nombre part dans `extra.dropped` de l'événement suivant.
 *
 * Aucune méthode publique ne laisse sortir d'exception (§1.3).
 */
final class Client
{
    private const MAX_EVENTS_PER_REQUEST = 100;
    private const RETRY_DELAYS = [1, 2, 4, 8, 16];
    private const MAX_PENDING_EVENTS = 100;
    private const MAX_PENDING_BYTES = 1000000;
    private const SAME_ERROR_INTERVAL = 60;

    private Options $options;
    private Clock $clock;
    private Store $store;
    private Sender $sender;
    private EventFactory $factory;
    private Scope $scope;
    private ?Request $request;
    private SignalAggregator $signals;
    private Blocklist $blocklist;
    private bool $deferred;

    /** @var list<array<string, mixed>> */
    private array $queue = [];
    /** @var list<array{event: array<string, mixed>, attempt: int, at: float, size: int}> */
    private array $pending = [];
    private int $dropped = 0;
    private int $captured = 0;
    /** @var array<string, float> */
    private array $recentErrors = [];
    /** @var list<\WeakReference<\Throwable>> */
    private array $recentExceptions = [];
    private bool $shutdownScheduled = false;
    private bool $sending = false;
    private ?int $blockedStatus = null;
    /** Statut décidé par l'application, s'il diffère de celui qui partira (voir setResponseStatus). */
    private ?int $responseStatus = null;
    /** @var list<array{string, string, array<string, mixed>, float, ?string}> signaux comptés après la réponse */
    private array $signalQueue = [];

    public function __construct(Options $options, Transport $transport, Store $store, Clock $clock, ?Request $request, bool $deferred)
    {
        $this->options = $options;
        $this->clock = $clock;
        $this->store = $store;
        $this->request = $request;
        $this->deferred = $deferred;
        $this->scope = new Scope();
        $this->factory = new EventFactory($options, $clock);
        $this->sender = new Sender($options, $transport, $store, $clock, [$this, 'log']);
        $this->signals = new SignalAggregator($store);
        $this->blocklist = new Blocklist($store);
    }

    /** Client de production : transport HTTP, mémoire partagée choisie selon l'hébergement, requête en cours. */
    public static function create(Options $options): self
    {
        $request = Request::fromGlobals($options->trustedProxies, $options->forwardedHeader);

        return new self(
            $options,
            new HttpTransport($options->connectTimeout, $options->timeout, 'error-explorer-php/'.ErrorExplorer::VERSION),
            self::store($options),
            new Clock(),
            $request,
            null !== $request,
        );
    }

    public function options(): Options
    {
        return $this->options;
    }

    public function scope(): Scope
    {
        return $this->scope;
    }

    public function request(): ?Request
    {
        return $this->request;
    }

    /** @return string|null identifiant de l'événement, null s'il n'est pas envoyé */
    public function captureException(\Throwable $e, string $mechanism = 'manual', bool $handled = true): ?string
    {
        try {
            foreach ($this->recentExceptions as $reference) {
                if ($reference->get() === $e) {
                    return null;
                }
            }
            $this->recentExceptions[] = \WeakReference::create($e);
            if (\count($this->recentExceptions) > 20) {
                array_shift($this->recentExceptions);
            }

            return $this->capture(function () use ($e, $mechanism, $handled): array {
                return $this->factory->fromThrowable($e, $mechanism, $handled, $this->scope, $this->request);
            });
        } catch (\Throwable $failure) {
            $this->log('capture impossible : '.$failure->getMessage());

            return null;
        }
    }

    /** @param string $level fatal, error, warning, info, debug, ou un niveau PSR-3 (critical, notice…) */
    public function captureMessage(string $message, string $level = 'info'): ?string
    {
        try {
            return $this->capture(function () use ($message, $level): array {
                return $this->factory->fromMessage($message, $level, $this->scope, $this->request);
            });
        } catch (\Throwable $failure) {
            $this->log('capture impossible : '.$failure->getMessage());

            return null;
        }
    }

    /**
     * Erreur PHP. La même erreur (type, fichier, ligne, message) n'est remontée qu'une fois par minute pour tout
     * le site, grâce à la mémoire partagée : un avertissement dans une boucle ou sur une page très visitée ne
     * produit pas des milliers d'événements.
     *
     * @param array<int, array<string, mixed>> $trace
     */
    public function captureError(int $type, string $message, string $file, int $line, array $trace, string $mechanism): ?string
    {
        try {
            $key = $type.'|'.$file.'|'.$line.'|'.$message;
            $now = $this->clock->now();
            if (isset($this->recentErrors[$key]) && $now - $this->recentErrors[$key] < self::SAME_ERROR_INTERVAL) {
                return null;
            }
            $this->recentErrors[$key] = $now;
            if (\count($this->recentErrors) > 200) {
                array_shift($this->recentErrors);
            }
            if ($this->seenElsewhere($key, $now)) {
                return null;
            }

            return $this->capture(function () use ($type, $message, $file, $line, $trace, $mechanism): array {
                return $this->factory->fromError($type, $message, $file, $line, $trace, $mechanism, $this->scope, $this->request);
            });
        } catch (\Throwable $failure) {
            $this->log('capture impossible : '.$failure->getMessage());

            return null;
        }
    }

    private function seenElsewhere(string $key, float $now): bool
    {
        $hash = substr(sha1($key), 0, 16);
        $seen = false;
        $this->store->update('recent-errors', static function (?array $recent) use ($hash, $now, &$seen): array {
            $kept = [];
            foreach (\is_array($recent) ? $recent : [] as $known => $at) {
                if (is_numeric($at) && $now - (float) $at < self::SAME_ERROR_INTERVAL) {
                    $kept[(string) $known] = (float) $at;
                }
            }
            if (isset($kept['e'.$hash])) {
                $seen = true;
            } else {
                $kept['e'.$hash] = $now;
            }

            return \array_slice($kept, -500, null, true);
        });

        return $seen;
    }

    /**
     * Échec de connexion (§4.4, signal `auth_failure`). $account, l'identifiant essayé, ne sert qu'à compter les
     * comptes différents : seule une empreinte en est gardée, jamais envoyée.
     */
    public function authFailure(?string $account = null): void
    {
        $this->signal('auth_failure', null, $account);
    }

    /**
     * Compte un signal de sécurité pour la requête en cours. Il n'est inscrit dans la mémoire partagée qu'après
     * la réponse au visiteur : pendant un scan, c'est là que se concentre le travail.
     *
     * @param 'not_found'|'auth_failure'|'access_denied'|'blocked' $signal
     */
    public function signal(string $signal, ?int $status = null, ?string $account = null): void
    {
        try {
            if (!$this->options->isEnabled() || !$this->options->security) {
                return;
            }
            $ip = null === $this->request ? null : $this->request->clientIp();
            if (null === $ip) {
                return;
            }
            if (\count($this->signalQueue) < 20) {
                $this->signalQueue[] = [$signal, $ip, $this->factory->sample($this->request, $status), $this->clock->now(), $account];
            }
            $this->scheduleShutdown();
        } catch (\Throwable $failure) {
            $this->log('signal impossible : '.$failure->getMessage());
        }
    }

    /**
     * Adresse du client dans la liste de blocage (§5.2) ? Compte alors le signal `blocked` ; c'est à l'appelant
     * de répondre 403 sans exécuter l'application.
     */
    public function isBlocked(): bool
    {
        try {
            if (!$this->options->isEnabled() || !$this->options->blocklist || null === $this->request) {
                return false;
            }
            $ip = $this->request->clientIp();
            if (null === $ip || !$this->blocklist->isBlocked($ip, $this->clock->now())) {
                return false;
            }
            $this->blockedStatus = 403;
            $this->signal('blocked', 403);
            $this->scheduleShutdown();

            return true;
        } catch (\Throwable $failure) {
            $this->log('liste de blocage illisible : '.$failure->getMessage());

            return false;
        }
    }

    /**
     * Statut que l'application a décidé pour cette requête, quand la réponse envoyée en porte un autre : WordPress juge
     * une page introuvable (404) puis redirige vers une adresse voisine (301). Le signal de fin de requête suit ce
     * statut-là. Sans appel, c'est celui de la réponse (http_response_code).
     */
    public function setResponseStatus(int $status): void
    {
        if ($status >= 100 && $status <= 599) {
            $this->responseStatus = $status;
        }
    }

    /** Envoie tout de suite ce qui attend. */
    public function flush(): void
    {
        try {
            $this->send(false);
        } catch (\Throwable $failure) {
            $this->log('envoi impossible : '.$failure->getMessage());
        }
    }

    /**
     * Fin du processus (fonction d'arrêt installée par ErrorExplorer::init) : compte la réponse comme signal
     * (404, 401, 403), puis programme l'envoi en toute dernière fonction d'arrêt. En ligne de commande, dernier
     * essai pour les événements encore en attente.
     */
    public function shutdown(): void
    {
        try {
            if (null !== $this->request && null === $this->blockedStatus) {
                $status = $this->responseStatus ?? http_response_code();
                if (404 === $status) {
                    $this->signal('not_found', 404);
                } elseif (401 === $status || 403 === $status) {
                    $this->signal('access_denied', $status);
                }
            }
            if ($this->deferred) {
                $this->scheduleShutdown();
            } else {
                $this->send(true);
            }
        } catch (\Throwable $failure) {
            $this->log('arrêt : '.$failure->getMessage());
        }
    }

    /** @internal dernière fonction d'arrêt */
    public function finish(): void
    {
        try {
            if (!$this->options->isEnabled()) {
                return;
            }
            $this->finishRequest();
            foreach ($this->signalQueue as [$signal, $ip, $sample, $at, $account]) {
                foreach ($this->signals->record($signal, $ip, $sample, $at, $account) as $window) {
                    $this->queue[] = $this->factory->security($window);
                }
            }
            $this->signalQueue = [];
            $now = $this->clock->now();
            foreach ($this->options->security ? $this->signals->collect($now) : [] as $window) {
                $this->queue[] = $this->factory->security($window);
            }
            if (null !== $this->request && [] === $this->options->trustedProxies && $this->request->hasForwardingHeaders()) {
                $this->log('requête reçue avec X-Forwarded-For ou Forwarded : si le site est derrière un proxy ou un répartiteur de charge, déclarez-le dans trusted_proxies, sinon tous les visiteurs ont son adresse (et la bloquer bloquerait tout le monde).');
            }
            $refresh = $this->options->blocklist && null !== $this->request && $this->blocklist->isRefreshDue($now);
            if ([] === $this->queue && [] === $this->pending && !$refresh) {
                return;
            }
            $this->send(true);
            if ($refresh) {
                $this->blocklist->refresh($this->sender, $this->clock->now());
            }
        } catch (\Throwable $failure) {
            $this->log('envoi impossible : '.$failure->getMessage());
        }
    }

    /**
     * Journal local, au plus une fois par heure pour un même message : en PHP-FPM, chaque requête est un
     * nouveau processus.
     */
    public function log(string $message): void
    {
        try {
            $now = $this->clock->now();
            $hash = substr(sha1($message), 0, 12);
            $fresh = true;
            $this->store->update('logged', static function (?array $logged) use ($hash, $now, &$fresh): array {
                $logged = \is_array($logged) ? $logged : [];
                if (isset($logged[$hash]) && is_numeric($logged[$hash]) && $now - (float) $logged[$hash] < 3600) {
                    $fresh = false;

                    return $logged;
                }
                $logged[$hash] = $now;

                return \array_slice($logged, -50, null, true);
            });
            if (!$fresh) {
                return;
            }
            if (null !== $this->options->logger) {
                ($this->options->logger)('[Error Explorer] '.$message);
            } else {
                error_log('[Error Explorer] '.$message);
            }
        } catch (\Throwable $e) {
            // Le journal lui-même ne doit rien casser.
        }
    }

    /** @param callable(): array<string, mixed> $build */
    private function capture(callable $build): ?string
    {
        if (!$this->options->isEnabled() || $this->captured >= self::MAX_EVENTS_PER_REQUEST && $this->deferred) {
            return null;
        }
        $event = $build();
        if (null !== $this->options->beforeSend) {
            $event = ($this->options->beforeSend)($event);
            if (!\is_array($event)) {
                return null;
            }
        }
        ++$this->captured;
        $id = \is_string($event['event_id'] ?? null) ? $event['event_id'] : null;
        $this->enqueue($event);

        return $id;
    }

    /** @param array<string, mixed> $event */
    private function enqueue(array $event): void
    {
        if ($this->dropped > 0 && 'error' === ($event['type'] ?? null)) {
            $extra = $event['extra'] ?? new \stdClass();
            if ($extra instanceof \stdClass) {
                $extra->dropped = $this->dropped;
                $event['extra'] = $extra;
                $this->dropped = 0;
            }
        }
        $this->queue[] = $event;
        if ($this->deferred) {
            $this->scheduleShutdown();

            return;
        }
        $this->send(false);
    }

    private function send(bool $final): void
    {
        if ($this->sending) {
            return;
        }
        $this->sending = true;
        try {
            $now = $this->clock->now();
            $events = $this->queue;
            $this->queue = [];
            $kept = [];
            $attempts = [];
            foreach ($this->pending as $entry) {
                if ($final || $entry['at'] <= $now) {
                    $events[] = $entry['event'];
                    $attempts[self::idOf($entry['event'])] = $entry['attempt'];
                } else {
                    $kept[] = $entry;
                }
            }
            $this->pending = $kept;
            if ([] === $events) {
                return;
            }
            if (!$final && !$this->deferred && $this->sender->isSuspended()) {
                // Envois suspendus : les événements attendent la fin de la pause sans user leurs renvois.
                foreach ($events as $event) {
                    $this->pending[] = ['event' => $event, 'attempt' => $attempts[self::idOf($event)] ?? 0, 'at' => $now + 1, 'size' => \strlen((string) json_encode($event, \JSON_PARTIAL_OUTPUT_ON_ERROR))];
                }
                $this->trimPending();

                return;
            }
            $retry = $this->sender->send($events);
            if ($this->deferred) {
                // Requête web : un seul renvoi, une seconde plus tard.
                if ([] !== $retry && !$this->sender->isSuspended()) {
                    $this->clock->sleep(1);
                    $retry = $this->sender->send($retry);
                }
                if ([] !== $retry) {
                    $this->log(\count($retry).' événement(s) non envoyé(s) : Error Explorer injoignable.');
                }

                return;
            }
            $this->keepForRetry($retry, $attempts, $now, $final);
        } finally {
            $this->sending = false;
        }
    }

    /**
     * @param list<array<string, mixed>> $events
     * @param array<string, int>         $attempts renvois déjà faits, par event_id
     */
    private function keepForRetry(array $events, array $attempts, float $now, bool $final): void
    {
        foreach ($events as $event) {
            $attempt = ($attempts[self::idOf($event)] ?? 0) + 1;
            if ($final || $attempt > \count(self::RETRY_DELAYS)) {
                ++$this->dropped;
                continue;
            }
            $size = \strlen((string) json_encode($event, \JSON_PARTIAL_OUTPUT_ON_ERROR));
            $this->pending[] = ['event' => $event, 'attempt' => $attempt, 'at' => $now + self::RETRY_DELAYS[$attempt - 1], 'size' => $size];
        }
        $this->trimPending();
    }

    /** 100 événements ou 1 Mo en attente au plus : les plus anciens sont abandonnés et comptés. */
    private function trimPending(): void
    {
        $bytes = array_sum(array_column($this->pending, 'size'));
        while ([] !== $this->pending && (\count($this->pending) > self::MAX_PENDING_EVENTS || $bytes > self::MAX_PENDING_BYTES)) {
            $oldest = array_shift($this->pending);
            $bytes -= $oldest['size'];
            ++$this->dropped;
        }
    }

    /** @param array<string, mixed> $event */
    private static function idOf(array $event): string
    {
        return \is_string($event['event_id'] ?? null) ? $event['event_id'] : '';
    }

    /**
     * Programme finish() en toute dernière fonction d'arrêt : le relais, exécuté à son tour pendant l'arrêt,
     * l'ajoute derrière les fonctions que l'application a enregistrées entre-temps.
     */
    private function scheduleShutdown(): void
    {
        if ($this->shutdownScheduled || !$this->deferred) {
            return;
        }
        $this->shutdownScheduled = true;
        register_shutdown_function(function (): void {
            register_shutdown_function([$this, 'finish']);
        });
    }

    /**
     * Ferme la connexion avec le visiteur et libère la session : sans cela, les requêtes suivantes du même
     * visiteur attendraient la fin de l'envoi, le fichier de session restant verrouillé.
     */
    private function finishRequest(): void
    {
        if (null === $this->request) {
            return;
        }
        if (\PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        if (!$this->options->finishRequest) {
            return;
        }
        if (\function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (\function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }

    private static function store(Options $options): Store
    {
        // Dérivé du secret : un autre compte de l'hébergement, qui peut connaître la clé (non secrète), ne peut
        // pas deviner le nom du dossier pour le créer à l'avance.
        $namespace = substr(hash_hmac('sha256', $options->key.'|'.$options->endpoint, $options->secret), 0, 16);
        $file = new FileStore($options->storageDir ?? sys_get_temp_dir(), $namespace);
        switch ($options->storage) {
            case 'none':
                return new MemoryStore(false);
            case 'apcu':
                return ApcuStore::supported() ? new ApcuStore($namespace) : new MemoryStore(false);
            case 'file':
                return $file;
            default:
                if (ApcuStore::supported()) {
                    return new ApcuStore($namespace);
                }

                return $file->isAvailable() ? $file : new MemoryStore(false);
        }
    }
}
