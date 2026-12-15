<?php

declare(strict_types=1);

namespace ErrorExplorer\Support;

/**
 * Adresses IPv4 et IPv6 : forme canonique, appartenance à une plage CIDR, adresses privées.
 *
 * @internal
 */
final class IpAddress
{
    /** Jamais bloquées (§5.2, point 5) : bouclage, privées, lien local. */
    private const PRIVATE_RANGES = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '::1/128', 'fc00::/7', 'fe80::/10'];

    /** Forme canonique (`2001:DB8:0::1` → `2001:db8::1`), ou null si ce n'est pas une adresse. */
    public static function normalize(string $ip): ?string
    {
        $ip = trim($ip);
        if (false === filter_var($ip, \FILTER_VALIDATE_IP)) {
            return null;
        }
        $binary = @inet_pton($ip);
        if (false === $binary) {
            return null;
        }
        $mapped = self::unmapped($binary);
        $text = inet_ntop($mapped);

        return false === $text ? null : $text;
    }

    /** `203.0.113.0/24`, `2001:db8::/32` ou une adresse seule. */
    public static function inRange(string $ip, string $range): bool
    {
        $address = @inet_pton($ip);
        if (false === $address) {
            return false;
        }
        $address = self::unmapped($address);
        $parts = explode('/', $range, 2);
        $network = @inet_pton($parts[0]);
        if (false === $network) {
            return false;
        }
        $network = self::unmapped($network);
        if (\strlen($network) !== \strlen($address)) {
            return false;
        }
        $bits = \strlen($address) * 8;
        $prefix = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : $bits;
        if ($prefix > $bits) {
            return false;
        }
        $bytes = intdiv($prefix, 8);
        if (0 !== strncmp($address, $network, $bytes)) {
            return false;
        }
        $rest = $prefix % 8;
        if (0 === $rest) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (\ord($address[$bytes]) & $mask) === (\ord($network[$bytes]) & $mask);
    }

    public static function isValidRange(string $range): bool
    {
        $parts = explode('/', $range, 2);
        $network = @inet_pton($parts[0]);
        if (false === $network || false === filter_var($parts[0], \FILTER_VALIDATE_IP)) {
            return false;
        }

        return !isset($parts[1]) || (ctype_digit($parts[1]) && (int) $parts[1] <= \strlen($network) * 8);
    }

    public static function isPrivate(string $ip): bool
    {
        foreach (self::PRIVATE_RANGES as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /** `::ffff:192.0.2.1` est traitée comme `192.0.2.1`. */
    private static function unmapped(string $binary): string
    {
        if (16 === \strlen($binary) && 0 === strncmp($binary, str_repeat("\0", 10)."\xff\xff", 12)) {
            return substr($binary, 12);
        }

        return $binary;
    }
}
