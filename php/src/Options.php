<?php

declare(strict_types=1);

namespace ErrorExplorer;

use ErrorExplorer\Support\IpAddress;

/**
 * Configuration du SDK. Une option invalide est ignorée et signalée une fois dans le journal PHP : le SDK ne
 * lève jamais d'exception, même mal configuré (§1.3).
 */
final class Options
{
    public const DEFAULT_ENDPOINT = 'https://ingest.error-explorer.eu';

    /** Identifiant de clé serveur (`eek_…`). */
    public string $key = '';
    /** Secret de signature (`ees_…`), jamais envoyé. */
    public string $secret = '';
    public string $endpoint = self::DEFAULT_ENDPOINT;
    /** Clé publique du site (eepk_…), pour le script navigateur (ErrorExplorer::browserScript). */
    public ?string $publicKey = null;
    public string $environment = 'production';
    public ?string $release = null;
    /** SHA Git complet du code déployé. */
    public ?string $commit = null;
    public ?string $serverName = null;
    /** Racine du projet : les chemins des frames lui sont relatifs. Par défaut, celle du projet Composer. */
    public ?string $projectRoot = null;
    /** @var list<string> dossiers hors application, en plus de vendor/, node_modules/, wp-includes/ et wp-admin/ */
    public array $inAppExclude = [];
    /** Envoie aussi l'adresse e-mail et le nom d'utilisateur (§4.3). */
    public bool $sendPii = false;
    /** @var list<string> clés sensibles en plus de celles du protocole (§6.1) */
    public array $sensitiveKeys = [];
    /** @var list<string> adresses ou plages CIDR des proxys dont on lit X-Forwarded-For (§6.3) */
    public array $trustedProxies = [];
    /** En-tête posé par ces proxys : `x-forwarded-for` ou `forwarded`. L'autre n'est jamais lu. */
    public string $forwardedHeader = 'x-forwarded-for';
    /** Installe les gestionnaires d'erreurs, d'exceptions et d'arrêt. */
    public bool $registerHandlers = true;
    /** Types d'erreurs PHP remontés, dans la limite de error_reporting(). */
    public int $errorTypes = \E_ALL & ~\E_DEPRECATED & ~\E_USER_DEPRECATED;
    /** Lignes de code envoyées autour de chaque frame (0 à 5). */
    public int $contextLines = 5;
    /** Signaux de sécurité : réponses 404, 401 et 403, échecs de connexion, requêtes bloquées. */
    public bool $security = true;
    /** Refuse les requêtes des adresses de la liste de blocage du site (§5). */
    public bool $blocklist = true;
    /** `auto` (APCu, sinon fichier verrouillé), `apcu`, `file` ou `none`. */
    public string $storage = 'auto';
    /** Dossier du fichier verrouillé ; par défaut le dossier temporaire. */
    public ?string $storageDir = null;
    /** Ferme la connexion avec le visiteur avant d'envoyer (fastcgi_finish_request). */
    public bool $finishRequest = true;
    public float $connectTimeout = 2.0;
    public float $timeout = 5.0;
    /** @var (callable(array<string, mixed>): ?array<string, mixed>)|null modifie ou écarte (null) un événement `error` */
    public $beforeSend;
    /** @var (callable(string): void)|null journal local ; par défaut error_log() */
    public $logger;
    /** Nom du SDK dans l'enveloppe, pour les SDK Symfony, Laravel et WordPress construits sur celui-ci. */
    public string $sdkName = 'error-explorer/php';
    public string $sdkVersion = ErrorExplorer::VERSION;
    /** @var list<string> */
    public array $integrations = [];

    /** @var list<string> */
    private array $problems = [];

    /** @param array<string, mixed> $options */
    public static function fromArray(array $options): self
    {
        $self = new self();
        foreach ($options as $name => $value) {
            $self->set((string) $name, $value);
        }
        if (null === $self->serverName) {
            $host = gethostname();
            $self->serverName = false === $host || '' === $host ? null : substr($host, 0, 128);
        }
        if (null === $self->projectRoot) {
            $self->projectRoot = self::composerRoot();
        }

        return $self;
    }

    public function isEnabled(): bool
    {
        return 1 === preg_match('/^eek_[0-9A-Za-z]{22}$/', $this->key) && 1 === preg_match('/^ees_[0-9A-Za-z]{43}$/', $this->secret);
    }

    /** @return list<string> */
    public function problems(): array
    {
        $problems = $this->problems;
        if ('' === $this->key && '' === $this->secret) {
            $problems[] = 'clé et secret absents, rien ne sera envoyé';
        } elseif (!$this->isEnabled()) {
            $problems[] = 'clé (eek_…) ou secret (ees_…) mal formé, rien ne sera envoyé';
        }

        return $problems;
    }

    /** @param mixed $value */
    private function set(string $name, $value): void
    {
        switch ($name) {
            case 'key':
            case 'secret':
                $this->{$name} = \is_string($value) ? trim($value) : '';
                break;
            case 'public_key':
                if (\is_string($value) && 1 === preg_match('/^eepk_[0-9A-Za-z]{22}$/', trim($value))) {
                    $this->publicKey = trim($value);
                } elseif (null !== $value && '' !== $value) {
                    $this->problem($name);
                }
                break;
            case 'endpoint':
                if (\is_string($value) && 1 === preg_match('#^https?://[^/?\#]+(/[^?\#]*)?$#', $value)) {
                    $this->endpoint = rtrim($value, '/');
                } else {
                    $this->problem($name);
                }
                break;
            case 'environment':
                $env = \is_string($value) ? strtolower(trim($value)) : '';
                if (1 === preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $env)) {
                    $this->environment = $env;
                } else {
                    $this->problem($name);
                }
                break;
            case 'release':
                $this->release = \is_string($value) && '' !== trim($value) ? (string) substr(trim($value), 0, 200) : null;
                break;
            case 'commit':
                $commit = \is_string($value) ? strtolower(trim($value)) : '';
                if (1 === preg_match('/^[0-9a-f]{40}$/', $commit)) {
                    $this->commit = $commit;
                } elseif ('' !== $commit) {
                    $this->problem($name);
                }
                break;
            case 'server_name':
                $this->serverName = \is_string($value) && '' !== trim($value) ? (string) substr(trim($value), 0, 128) : null;
                break;
            case 'project_root':
                $root = \is_string($value) ? realpath($value) : false;
                if (false !== $root) {
                    $this->projectRoot = $root;
                } else {
                    $this->problem($name);
                }
                break;
            case 'in_app_exclude':
            case 'sensitive_keys':
            case 'integrations':
                $property = ['in_app_exclude' => 'inAppExclude', 'sensitive_keys' => 'sensitiveKeys', 'integrations' => 'integrations'][$name];
                $this->{$property} = self::strings($value);
                break;
            case 'trusted_proxies':
                $proxies = [];
                foreach (self::strings($value) as $proxy) {
                    if (IpAddress::isValidRange($proxy)) {
                        $proxies[] = $proxy;
                    } else {
                        $this->problem($name.' ('.$proxy.')');
                    }
                }
                $this->trustedProxies = $proxies;
                break;
            case 'forwarded_header':
                if (\in_array($value, ['x-forwarded-for', 'forwarded'], true)) {
                    $this->forwardedHeader = $value;
                } else {
                    $this->problem($name);
                }
                break;
            case 'send_pii':
            case 'register_handlers':
            case 'security':
            case 'blocklist':
            case 'finish_request':
                $property = lcfirst(str_replace('_', '', ucwords($name, '_')));
                $this->{$property} = (bool) $value;
                break;
            case 'error_types':
                if (\is_int($value)) {
                    $this->errorTypes = $value;
                } else {
                    $this->problem($name);
                }
                break;
            case 'context_lines':
                $this->contextLines = \is_int($value) ? max(0, min(5, $value)) : 5;
                break;
            case 'storage':
                if (\in_array($value, ['auto', 'apcu', 'file', 'none'], true)) {
                    $this->storage = $value;
                } else {
                    $this->problem($name);
                }
                break;
            case 'storage_dir':
                $this->storageDir = \is_string($value) && '' !== $value ? rtrim($value, '/\\') : null;
                break;
            case 'connect_timeout':
            case 'timeout':
                if ((\is_int($value) || \is_float($value)) && $value > 0) {
                    $this->{'timeout' === $name ? 'timeout' : 'connectTimeout'} = (float) min($value, 30);
                } else {
                    $this->problem($name);
                }
                break;
            case 'before_send':
            case 'logger':
                if (null === $value || \is_callable($value)) {
                    $this->{'logger' === $name ? 'logger' : 'beforeSend'} = $value;
                } else {
                    $this->problem($name);
                }
                break;
            case 'sdk_name':
            case 'sdk_version':
                if (\is_string($value) && '' !== $value) {
                    $this->{'sdk_name' === $name ? 'sdkName' : 'sdkVersion'} = $value;
                }
                break;
            default:
                $this->problems[] = 'option inconnue : '.$name;
        }
    }

    private function problem(string $name): void
    {
        $this->problems[] = 'option invalide ignorée : '.$name;
    }

    /**
     * @param mixed $value
     *
     * @return list<string>
     */
    private static function strings($value): array
    {
        $strings = [];
        foreach (\is_array($value) ? $value : [] as $item) {
            if (\is_string($item) && '' !== trim($item)) {
                $strings[] = trim($item);
            }
        }

        return $strings;
    }

    private static function composerRoot(): ?string
    {
        if (!class_exists(\Composer\InstalledVersions::class)) {
            return null;
        }
        $root = \Composer\InstalledVersions::getRootPackage();
        $path = realpath($root['install_path']);

        return false === $path ? null : $path;
    }
}
