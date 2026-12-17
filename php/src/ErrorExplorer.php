<?php

declare(strict_types=1);

namespace ErrorExplorer;

/**
 * Point d'entrée du SDK, à appeler le plus tôt possible (premières lignes du contrôleur frontal) :
 *
 *     ErrorExplorer\ErrorExplorer::init([
 *         'key' => 'eek_…',
 *         'secret' => getenv('ERROR_EXPLORER_SECRET'),
 *         'release' => 'boutique@2.3.1',
 *     ]);
 *
 * Toutes les méthodes sont sans effet tant que init() n'a pas été appelé, et aucune ne lève d'exception.
 */
final class ErrorExplorer
{
    public const VERSION = '0.1.0';

    private static ?Client $client = null;
    private static ?ErrorHandler $handler = null;

    /**
     * Installe les gestionnaires d'erreurs et, pour une requête web, applique la liste de blocage : une adresse
     * bloquée reçoit une réponse 403 et l'application ne s'exécute pas.
     *
     * @param array<string, mixed> $options
     */
    public static function init(array $options): ?Client
    {
        if (null !== self::$client) {
            // Déjà initialisé : un second appel installerait les gestionnaires deux fois.
            return self::$client;
        }
        try {
            $settings = Options::fromArray($options);
            $client = Client::create($settings);
            self::install($client);
            foreach ($settings->problems() as $problem) {
                if ($settings->isEnabled() || '' !== $settings->key || '' !== $settings->secret) {
                    $client->log($problem);
                }
            }
            if ($client->isBlocked()) {
                self::refuse();
            }

            return $client;
        } catch (\Throwable $e) {
            error_log('[Error Explorer] initialisation impossible : '.$e->getMessage());

            return null;
        }
    }

    /** Branche un client déjà construit (SDK de framework, tests). */
    public static function install(Client $client): void
    {
        self::$client = $client;
        if ($client->options()->registerHandlers && null === self::$handler) {
            self::$handler = new ErrorHandler($client, $client->options()->errorTypes);
            self::$handler->register();
        }
        register_shutdown_function([$client, 'shutdown']);
    }

    public static function client(): ?Client
    {
        return self::$client;
    }

    public static function captureException(\Throwable $e): ?string
    {
        return null === self::$client ? null : self::$client->captureException($e);
    }

    /** @param string $level fatal, error, warning, info, debug, ou un niveau PSR-3 (critical, notice…) */
    public static function captureMessage(string $message, string $level = 'info'): ?string
    {
        return null === self::$client ? null : self::$client->captureMessage($message, $level);
    }

    /**
     * @param array{type?: string, category?: string, message?: string, level?: string, data?: array<mixed>} $crumb
     */
    public static function addBreadcrumb(array $crumb): void
    {
        if (null !== self::$client) {
            self::$client->scope()->addBreadcrumb($crumb);
        }
    }

    /** @param array{id?: string|int, email?: string, username?: string}|null $user email et username ne partent qu'avec `send_pii` */
    public static function setUser(?array $user): void
    {
        if (null !== self::$client) {
            self::$client->scope()->setUser($user);
        }
    }

    public static function setTag(string $key, string $value): void
    {
        if (null !== self::$client) {
            self::$client->scope()->setTag($key, $value);
        }
    }

    /** @param array<mixed>|null $context */
    public static function setContext(string $name, ?array $context): void
    {
        if (null !== self::$client) {
            self::$client->scope()->setContext($name, $context);
        }
    }

    /** @param mixed $value */
    public static function setExtra(string $key, $value): void
    {
        if (null !== self::$client) {
            self::$client->scope()->setExtra($key, $value);
        }
    }

    /**
     * Échec de connexion : mot de passe faux, compte inconnu, double authentification ratée.
     *
     * @param string|null $account identifiant essayé, pour compter les comptes différents ; jamais envoyé
     */
    public static function authFailure(?string $account = null): void
    {
        if (null !== self::$client) {
            self::$client->authFailure($account);
        }
    }

    /**
     * Balises <script> du SDK navigateur, à placer dans le <head> : erreurs JavaScript des visiteurs. Reprend la clé
     * publique (option public_key), l'adresse de réception, l'environnement et la version du SDK PHP ; $config les
     * complète ou les remplace (options du SDK navigateur). Chaîne vide sans clé publique.
     *
     * @param array<string, mixed> $config
     */
    public static function browserScript(array $config = [], ?string $nonce = null): string
    {
        try {
            $options = null === self::$client ? null : self::$client->options();

            return Browser::script($config + (null === $options ? [] : [
                'key' => $options->publicKey,
                'endpoint' => $options->endpoint,
                'environment' => $options->environment,
                'release' => $options->release,
            ]), $nonce);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Statut décidé par l'application quand la réponse en porte un autre (une 404 redirigée, par exemple). */
    public static function setResponseStatus(int $status): void
    {
        if (null !== self::$client) {
            self::$client->setResponseStatus($status);
        }
    }

    public static function flush(): void
    {
        if (null !== self::$client) {
            self::$client->flush();
        }
    }

    /** @internal tests */
    public static function reset(): void
    {
        self::$client = null;
    }

    private static function refuse(): void
    {
        if (headers_sent() && null !== self::$client) {
            self::$client->log('adresse bloquée servie sans code 403 : une sortie a eu lieu avant ErrorExplorer::init(), à appeler en tout premier.');
        }
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo 'Forbidden';
        exit;
    }
}
