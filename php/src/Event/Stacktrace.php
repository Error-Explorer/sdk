<?php

declare(strict_types=1);

namespace ErrorExplorer\Event;

use ErrorExplorer\Support\Text;

/**
 * Frames structurées (§4.3), de celle où l'erreur a été levée vers le point d'entrée. Ni arguments ni
 * variables locales : seuls l'emplacement, la fonction et quelques lignes de code partent.
 *
 * @internal
 */
final class Stacktrace
{
    private const MAX_FRAMES = 100;
    private const LINE_LENGTH = 300;
    private const MAX_FILE_SIZE = 2097152;
    private const NOT_IN_APP = '#(^|/)(vendor|node_modules|wp-includes|wp-admin)/#';

    private ?string $root;
    /** @var list<string> */
    private array $exclude;
    private int $contextLines;
    /** @var array<string, list<string>|null> */
    private array $files = [];

    /** @param list<string> $exclude */
    public function __construct(?string $root, array $exclude, int $contextLines)
    {
        $this->root = null === $root ? null : rtrim(str_replace('\\', '/', $root), '/').'/';
        $this->exclude = array_map(static function (string $dir): string {
            return trim(str_replace('\\', '/', $dir), '/').'/';
        }, $exclude);
        $this->contextLines = $contextLines;
    }

    /** @return list<array<string, mixed>> */
    public function fromThrowable(\Throwable $e): array
    {
        return $this->build($e->getFile(), $e->getLine(), $e->getTrace());
    }

    /**
     * @param array<int, array<string, mixed>> $trace pile d'appels au format de debug_backtrace()
     *
     * @return list<array<string, mixed>>
     */
    public function build(?string $file, ?int $line, array $trace): array
    {
        $trace = array_values($trace);
        // Emplacement 0 : celui de l'erreur ; emplacement k : celui de l'appel trace[k-1]. La fonction d'un
        // emplacement est celle de trace[k] ; le dernier est le code de premier niveau. Une pile trop longue
        // garde ses 50 premiers et 50 derniers emplacements, sans lire le code des autres.
        $count = \count($trace) + 1;
        $kept = $count > self::MAX_FRAMES ? array_merge(range(0, 49), range($count - 50, $count - 1)) : range(0, $count - 1);
        $frames = [];
        foreach ($kept as $k) {
            $call = 0 === $k ? null : $trace[$k - 1];
            $frame = 0 === $k
                ? $this->frame($file, $line, $trace[0] ?? null)
                : $this->frame(
                    isset($call['file']) && \is_string($call['file']) ? $call['file'] : null,
                    isset($call['line']) && \is_int($call['line']) ? $call['line'] : null,
                    $trace[$k] ?? null,
                );
            if (null !== $frame) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    /**
     * @param array<string, mixed>|null $call
     *
     * @return array<string, mixed>|null
     */
    private function frame(?string $file, ?int $line, ?array $call): ?array
    {
        $frame = [];
        $function = null;
        if (null !== $call && isset($call['function']) && \is_string($call['function'])) {
            $function = Text::cut(self::functionName($call['function']), 300);
        }
        if (null !== $file && '' !== $file) {
            $abs = str_replace('\\', '/', $file);
            $frame['filename'] = Text::cut($this->relative($abs) ?? $abs, 1000);
            $frame['abs_path'] = Text::cut($abs, 2000);
        }
        if (null === $function && !isset($frame['filename'])) {
            return null;
        }
        $frame['function'] = $function;
        if (null !== $call && isset($call['class']) && \is_string($call['class'])) {
            $frame['module'] = Text::cut(self::className($call['class']), 300);
        }
        if (null !== $line && $line > 0) {
            $frame['lineno'] = $line;
        }
        $abs = isset($frame['abs_path']) ? str_replace('\\', '/', (string) $file) : null;
        $frame['in_app'] = null !== $abs && $this->inApp($abs);
        if (null !== $file && null !== $line && $line > 0) {
            $frame += $this->context($file, $line);
        }

        return $frame;
    }

    public function inApp(string $abs): bool
    {
        $relative = $this->relative($abs);
        if (null === $relative) {
            // Hors du projet (bibliothèque standard, extension PHP), ou racine inconnue : seul le chemin juge.
            return null === $this->root && 1 !== preg_match(self::NOT_IN_APP, $abs);
        }
        if (1 === preg_match(self::NOT_IN_APP, $relative)) {
            return false;
        }
        foreach ($this->exclude as $dir) {
            if (Text::startsWith($relative, $dir)) {
                return false;
            }
        }

        return true;
    }

    private function relative(string $abs): ?string
    {
        if (null === $this->root || !Text::startsWith($abs, $this->root)) {
            return null;
        }
        $relative = (string) substr($abs, \strlen($this->root));

        return '' === $relative ? null : $relative;
    }

    /** @return array<string, mixed> */
    private function context(string $file, int $line): array
    {
        if (0 === $this->contextLines) {
            return [];
        }
        $lines = $this->lines($file);
        if (null === $lines || !isset($lines[$line - 1])) {
            return [];
        }
        $cut = static function (string $text): string {
            return Text::cut(rtrim($text, "\r\n"), self::LINE_LENGTH);
        };
        $start = max(0, $line - 1 - $this->contextLines);

        return [
            'pre_context' => array_map($cut, \array_slice($lines, $start, $line - 1 - $start)),
            'context_line' => $cut($lines[$line - 1]),
            'post_context' => array_map($cut, \array_slice($lines, $line, $this->contextLines)),
        ];
    }

    /** @return list<string>|null */
    private function lines(string $file): ?array
    {
        if (\array_key_exists($file, $this->files)) {
            return $this->files[$file];
        }
        $lines = null;
        // Code évalué (« … : eval()'d code ») ou fichier illisible : pas de contexte.
        if (is_file($file) && is_readable($file) && (int) @filesize($file) <= self::MAX_FILE_SIZE) {
            $read = @file($file);
            $lines = false === $read ? null : $read;
        }
        if (\count($this->files) >= 50) {
            $this->files = [];
        }

        return $this->files[$file] = $lines;
    }

    /**
     * Fonctions anonymes : `{closure}` quelle que soit la version. PHP 7 les préfixe de l'espace de noms
     * (`App\{closure}`), PHP 8.4 y ajoute leur emplacement (`{closure:src/a.php:12}`).
     */
    private static function functionName(string $function): string
    {
        return Text::contains($function, '{closure') ? '{closure}' : $function;
    }

    /** Classe anonyme : `class@anonymous/chemin/fichier.php:12$0` devient `class@anonymous`. */
    private static function className(string $class): string
    {
        $pos = strpos($class, '@anonymous');

        return false === $pos ? $class : substr($class, 0, $pos + 10);
    }
}
