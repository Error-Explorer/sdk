<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testConnectionAddressByDefault(): void
    {
        $request = Factory::request(['HTTP_X_FORWARDED_FOR' => '1.2.3.4']);

        self::assertSame('45.146.164.110', $request->clientIp());
    }

    public function testForwardedForReadFromRightToLeftBehindTrustedProxies(): void
    {
        // Le client a forgé « 1.2.3.4 » ; le proxy a ajouté l'adresse vue, puis le répartiteur de charge.
        $request = Factory::request(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.50, 10.0.0.9'], [], ['10.0.0.0/8']);

        self::assertSame('203.0.113.50', $request->clientIp());
    }

    public function testForwardedHeader(): void
    {
        $request = Factory::request(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_FORWARDED' => 'for=192.0.2.60;proto=https, for="[2001:db8:cafe::17]:4711"'], [], ['10.0.0.2'], 'forwarded');

        self::assertSame('2001:db8:cafe::17', $request->clientIp());
    }

    public function testTheOtherForwardingHeaderIsNeverRead(): void
    {
        // Le proxy pose Forwarded ; le X-Forwarded-For forgé par le visiteur traverse sans être touché.
        $forwarded = Factory::request(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4', 'HTTP_FORWARDED' => 'for=203.0.113.50'], [], ['10.0.0.2'], 'forwarded');
        // Le proxy pose X-Forwarded-For ; un Forwarded forgé est ignoré, même sans X-Forwarded-For.
        $xff = Factory::request(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_FORWARDED' => 'for=1.2.3.4'], [], ['10.0.0.2']);

        self::assertSame('203.0.113.50', $forwarded->clientIp());
        self::assertSame('10.0.0.2', $xff->clientIp());
    }

    public function testUnreadableForwardedEntryStopsAtLastSafeAddress(): void
    {
        $request = Factory::request(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50, n/importe-quoi'], [], ['10.0.0.0/8']);

        self::assertSame('10.0.0.2', $request->clientIp());
    }

    public function testUrlSchemeFromTrustedProxyOnly(): void
    {
        $proxied = Factory::request(['HTTPS' => '', 'REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https'], [], ['10.0.0.0/8']);
        $direct = Factory::request(['HTTPS' => '', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        self::assertSame('https://boulangerie-martin.fr/produits?id=12', $proxied->url());
        self::assertSame('http://boulangerie-martin.fr/produits?id=12', $direct->url());
    }

    public function testHeadersAndQuery(): void
    {
        $request = Factory::request(['CONTENT_TYPE' => 'text/html', 'HTTP_ACCEPT_LANGUAGE' => 'fr'], ['id' => '12', 'tags' => ['a', 'b'], 'filter' => ['price' => ['min' => 1]]]);

        self::assertEquals(['Host' => 'boulangerie-martin.fr', 'User-Agent' => 'Mozilla/5.0', 'Content-Type' => 'text/html', 'Accept-Language' => 'fr'], $request->headers());
        self::assertSame(['id' => '12', 'tags' => ['a', 'b'], 'filter' => '{"price":{"min":1}}'], $request->query());
        self::assertSame('/produits', $request->path());
    }
}
