<?php

declare(strict_types=1);

namespace ErrorExplorer\Support;

/**
 * Textes envoyés : UTF-8 valide et longueur bornée en caractères (§9), sans dépendre de mbstring.
 *
 * @internal
 */
final class Text
{
    public const ELLIPSIS = '…';

    /** Remplace les octets invalides par U+FFFD : json_encode refuserait sinon tout l'événement. */
    public static function utf8(string $text): string
    {
        if (1 === preg_match('//u', $text)) {
            return $text;
        }

        return htmlspecialchars_decode(htmlspecialchars($text, \ENT_SUBSTITUTE | \ENT_NOQUOTES, 'UTF-8'), \ENT_NOQUOTES);
    }

    /** Coupe à $max caractères, suffixe « … » compris. */
    public static function cut(string $text, int $max): string
    {
        $text = self::utf8($text);
        if (\strlen($text) <= $max || self::length($text) <= $max) {
            return $text;
        }

        return self::sub($text, $max - 1).self::ELLIPSIS;
    }

    public static function length(string $text): int
    {
        if (\function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }

        return (int) preg_match_all('/./us', $text);
    }

    private static function sub(string $text, int $length): string
    {
        if (\function_exists('mb_substr')) {
            return mb_substr($text, 0, $length, 'UTF-8');
        }
        $parts = preg_split('//u', $text, $length + 1, \PREG_SPLIT_NO_EMPTY);

        return false === $parts ? '' : implode('', \array_slice($parts, 0, $length));
    }

    public static function contains(string $haystack, string $needle): bool
    {
        return '' === $needle || false !== strpos($haystack, $needle);
    }

    public static function startsWith(string $haystack, string $needle): bool
    {
        return 0 === strncmp($haystack, $needle, \strlen($needle));
    }
}
