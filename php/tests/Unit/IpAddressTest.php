<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Support\IpAddress;
use PHPUnit\Framework\TestCase;

final class IpAddressTest extends TestCase
{
    public function testNormalize(): void
    {
        self::assertSame('2001:db8::1', IpAddress::normalize('2001:DB8:0:0::1'));
        self::assertSame('192.0.2.1', IpAddress::normalize('::ffff:192.0.2.1'));
        self::assertSame('203.0.113.9', IpAddress::normalize(' 203.0.113.9 '));
        self::assertNull(IpAddress::normalize('203.0.113.300'));
        self::assertNull(IpAddress::normalize('unknown'));
    }

    public function testRanges(): void
    {
        self::assertTrue(IpAddress::inRange('203.0.113.77', '203.0.113.0/24'));
        self::assertFalse(IpAddress::inRange('203.0.114.1', '203.0.113.0/24'));
        self::assertTrue(IpAddress::inRange('172.31.255.1', '172.16.0.0/12'));
        self::assertFalse(IpAddress::inRange('172.32.0.1', '172.16.0.0/12'));
        self::assertTrue(IpAddress::inRange('2001:db8:abcd::1', '2001:db8::/32'));
        self::assertFalse(IpAddress::inRange('2001:db9::1', '2001:db8::/32'));
        self::assertTrue(IpAddress::inRange('45.146.164.110', '45.146.164.110'));
        self::assertFalse(IpAddress::inRange('45.146.164.110', '2001:db8::/32'));
        self::assertTrue(IpAddress::inRange('::ffff:10.1.2.3', '10.0.0.0/8'));
    }

    public function testPrivateAddressesAreNeverBlocked(): void
    {
        foreach (['127.0.0.1', '10.4.5.6', '172.16.0.1', '192.168.1.1', '::1', 'fd00::1'] as $ip) {
            self::assertTrue(IpAddress::isPrivate($ip), $ip);
        }
        self::assertFalse(IpAddress::isPrivate('45.146.164.110'));
    }

    public function testValidRanges(): void
    {
        self::assertTrue(IpAddress::isValidRange('10.0.0.0/8'));
        self::assertTrue(IpAddress::isValidRange('2001:db8::/32'));
        self::assertTrue(IpAddress::isValidRange('192.0.2.1'));
        self::assertFalse(IpAddress::isValidRange('10.0.0.0/33'));
        self::assertFalse(IpAddress::isValidRange('proxy.local'));
    }
}
