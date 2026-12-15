<?php

declare(strict_types=1);

namespace ErrorExplorer;

/**
 * Gestionnaires PHP : erreurs (avertissements, notices…), exceptions non attrapées et erreurs fatales, relevées
 * dans la fonction d'arrêt. Les gestionnaires déjà installés par l'application sont appelés ensuite.
 *
 * @internal
 */
final class ErrorHandler
{
    private const FATAL = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR;
    private const RESERVED_MEMORY = 32768;

    private Client $client;
    private int $types;
    /** @var callable|null */
    private $previousErrorHandler;
    /** @var callable|null */
    private $previousExceptionHandler;
    private ?string $reserved = null;
    private ?string $uncaught = null;

    public function __construct(Client $client, int $types)
    {
        $this->client = $client;
        $this->types = $types;
    }

    public function register(): void
    {
        $this->previousErrorHandler = set_error_handler([$this, 'handleError']);
        $this->previousExceptionHandler = set_exception_handler([$this, 'handleException']);
        // De quoi construire l'événement d'un dépassement de mémoire.
        $this->reserved = str_repeat('x', self::RESERVED_MEMORY);
        register_shutdown_function([$this, 'handleShutdown']);
    }

    /** @internal appelé par PHP */
    public function handleError(int $type, string $message, string $file = '', int $line = 0): bool
    {
        // error_reporting() exclut aussi les erreurs masquées par l'opérateur @.
        if (0 !== ($type & $this->types & error_reporting())) {
            $trace = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS);
            while ([] !== $trace && isset($trace[0]['class']) && 0 === strpos($trace[0]['class'], __NAMESPACE__.'\\')) {
                array_shift($trace);
            }
            $this->client->captureError($type, $message, $file, $line, $trace, 'error_handler');
        }
        if (null !== $this->previousErrorHandler) {
            return false !== ($this->previousErrorHandler)($type, $message, $file, $line);
        }

        // Le traitement habituel de PHP (affichage, journal) continue.
        return false;
    }

    /** @internal appelé par PHP */
    public function handleException(\Throwable $e): void
    {
        $this->client->captureException($e, 'exception_handler', false);
        if (null !== $this->previousExceptionHandler) {
            ($this->previousExceptionHandler)($e);

            return;
        }
        // Sans autre gestionnaire, PHP doit garder son comportement : journal « Uncaught … » et réponse 500.
        // L'exception relancée d'ici devient l'erreur fatale que handleShutdown ne remontera pas une seconde fois.
        $this->uncaught = \get_class($e);
        throw $e;
    }

    /** @internal appelé par PHP */
    public function handleShutdown(): void
    {
        $error = error_get_last();
        if (null !== $this->reserved) {
            // Libère la réserve : de quoi construire l'événement d'un dépassement de mémoire.
            $this->reserved = null;
        }
        if (null !== $error && 0 !== ($error['type'] & self::FATAL)) {
            if (false !== strpos($error['message'], 'Allowed memory size')) {
                self::raiseMemoryLimit();
            }
            $rethrown = null !== $this->uncaught && 0 === strpos($error['message'], 'Uncaught '.$this->uncaught);
            if (!$rethrown) {
                $this->client->captureError($error['type'], $error['message'], $error['file'], $error['line'], [], 'shutdown');
            }
        }
    }

    private static function raiseMemoryLimit(): void
    {
        $limit = (string) ini_get('memory_limit');
        if (1 !== preg_match('/^(\d+)([kmg]?)$/i', trim($limit), $match)) {
            return;
        }
        $bytes = (int) $match[1] * ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower($match[2])];
        @ini_set('memory_limit', (string) ($bytes + 10485760));
    }
}
