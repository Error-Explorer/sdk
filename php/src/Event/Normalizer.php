<?php

declare(strict_types=1);

namespace ErrorExplorer\Event;

use ErrorExplorer\Support\Text;

/**
 * Données libres (`extra`, `contexts`, `breadcrumbs[].data`) ramenées à du JSON sûr : profondeur ≤ 5 (§9),
 * objets et ressources décrits par leur type, textes et listes bornés.
 *
 * @internal
 */
final class Normalizer
{
    public const DEPTH_EXCEEDED = '[Depth exceeded]';
    private const MAX_DEPTH = 5;
    private const MAX_ITEMS = 100;
    private const MAX_STRING = 2000;

    /**
     * Un objet JSON, jamais une liste : `[]` serait refusé là où le schéma attend un objet.
     *
     * @param array<mixed> $data
     */
    public static function object(array $data, int $maxKeys = self::MAX_ITEMS): \stdClass
    {
        $normalized = self::value(\array_slice($data, 0, $maxKeys, true), 1);
        $object = new \stdClass();
        foreach (\is_array($normalized) ? $normalized : [] as $key => $value) {
            $object->{(string) $key} = $value;
        }

        return $object;
    }

    /**
     * Arbre normalisé (objets JsonSerializable déjà sérialisés) : le filtre passe ensuite sur ce qui partira
     * vraiment.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function tree(array $data, int $maxKeys = self::MAX_ITEMS): array
    {
        $tree = self::value(\array_slice($data, 0, $maxKeys, true), 1);

        return \is_array($tree) ? $tree : [];
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    public static function value($value, int $depth = 1)
    {
        if (null === $value || \is_bool($value) || \is_int($value)) {
            return $value;
        }
        if (\is_float($value)) {
            return is_finite($value) ? $value : (string) $value;
        }
        if (\is_string($value)) {
            return Text::cut($value, self::MAX_STRING);
        }
        if (\is_array($value)) {
            if ($depth > self::MAX_DEPTH) {
                return self::DEPTH_EXCEEDED;
            }
            $normalized = [];
            foreach (\array_slice($value, 0, self::MAX_ITEMS, true) as $key => $item) {
                $normalized[\is_string($key) ? Text::cut($key, 200) : $key] = self::value($item, $depth + 1);
            }

            return $normalized;
        }
        if ($value instanceof \JsonSerializable && $depth <= self::MAX_DEPTH) {
            try {
                return self::value($value->jsonSerialize(), $depth);
            } catch (\Throwable $e) {
                return '[object '.\get_class($value).']';
            }
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DATE_ATOM);
        }
        if (\is_object($value)) {
            return '[object '.\get_class($value).']';
        }

        return '['.(\is_resource($value) ? 'resource' : \gettype($value)).']';
    }
}

