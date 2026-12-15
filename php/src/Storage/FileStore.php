<?php

declare(strict_types=1);

namespace ErrorExplorer\Storage;

/**
 * Fichier verrouillé dans le dossier temporaire, quand APCu manque (hébergement mutualisé, ligne de commande).
 * Un dossier par site, réservé à l'utilisateur qui le crée : il contient des adresses de visiteurs.
 *
 * @internal
 */
final class FileStore implements Store
{
    private const LOCK_WAIT_US = 50000;

    private string $dir;
    private ?bool $ready = null;

    public function __construct(string $baseDir, string $namespace)
    {
        $this->dir = rtrim($baseDir, '/\\').\DIRECTORY_SEPARATOR.'error-explorer-'.$namespace;
    }

    public function isAvailable(): bool
    {
        if (null !== $this->ready) {
            return $this->ready;
        }
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
        // Ni lien symbolique, ni droits pour le groupe ou les autres : un dossier en 0700 où l'on peut écrire est
        // à nous, même sans l'extension posix (souvent désactivée en mutualisé).
        $perms = @fileperms($this->dir);
        $this->ready = is_dir($this->dir) && !is_link($this->dir) && is_writable($this->dir)
            && false !== $perms && 0 === ($perms & 0077)
            && (!\function_exists('posix_geteuid') || @fileowner($this->dir) === posix_geteuid());

        return $this->ready;
    }

    public function get(string $key): ?array
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return null;
        }
        try {
            if (!@flock($handle, \LOCK_SH)) {
                return null;
            }

            return self::decode((string) stream_get_contents($handle));
        } finally {
            @flock($handle, \LOCK_UN);
            fclose($handle);
        }
    }

    public function update(string $key, callable $update): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }
        $path = $this->path($key);
        if (is_link($path)) {
            return false;
        }
        $old = umask(0077);
        $handle = @fopen($path, 'c+');
        umask($old);
        if (false === $handle) {
            return false;
        }
        try {
            $waited = 0;
            while (!@flock($handle, \LOCK_EX | \LOCK_NB)) {
                if ($waited >= self::LOCK_WAIT_US) {
                    return false;
                }
                usleep(1000);
                $waited += 1000;
            }
            $value = $update(self::decode((string) stream_get_contents($handle)));
            $json = null === $value ? '' : json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR);
            // Disque plein, quota : pas d'avertissement PHP dans les journaux du site, juste un échec.
            $json = false === $json ? '' : $json;
            if (!@ftruncate($handle, 0) || !@rewind($handle)) {
                return false;
            }
            $written = @fwrite($handle, $json);
            @fflush($handle);

            return $written === \strlen($json);
        } finally {
            @flock($handle, \LOCK_UN);
            fclose($handle);
        }
    }

    private function path(string $key): string
    {
        return $this->dir.\DIRECTORY_SEPARATOR.preg_replace('/[^a-z0-9_-]/', '', $key).'.json';
    }

    /** @return array<mixed>|null */
    private static function decode(string $json): ?array
    {
        if ('' === $json) {
            return null;
        }
        $value = json_decode($json, true);

        return \is_array($value) ? $value : null;
    }
}
