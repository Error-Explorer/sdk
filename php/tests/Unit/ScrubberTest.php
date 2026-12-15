<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Event\Scrubber;
use PHPUnit\Framework\TestCase;

final class ScrubberTest extends TestCase
{
    public function testFiltersSensitiveKeysAtAnyDepth(): void
    {
        $scrubber = new Scrubber(['siret']);
        $data = $scrubber->scrub(['user_password' => 'x', 'X-Csrf-Token' => 'y', 'name' => 'Martin', 'nested' => ['API_KEY' => 'z', 'company_siret' => '123'], 'list' => [['auth' => 'a']]]);

        self::assertSame(['user_password' => '[Filtered]', 'X-Csrf-Token' => '[Filtered]', 'name' => 'Martin', 'nested' => ['API_KEY' => '[Filtered]', 'company_siret' => '[Filtered]'], 'list' => [['auth' => '[Filtered]']]], $data);
    }

    public function testKeptKeysAreLeftAsIs(): void
    {
        self::assertSame(['session' => 'anonyme-42'], (new Scrubber())->scrub(['session' => 'anonyme-42'], ['session']));
    }

    public function testFiltersUrlCredentialsQueryAndFragment(): void
    {
        $scrubber = new Scrubber();

        self::assertSame('https://[Filtered]@boutique.fr/a?id=1&token=[Filtered]#access_token=[Filtered]&state=ok', $scrubber->scrubUrl('https://admin:p@ss@boutique.fr/a?id=1&token=abc#access_token=xyz&state=ok'));
        self::assertSame('https://boutique.fr/contact@equipe?q=1', $scrubber->scrubUrl('https://boutique.fr/contact@equipe?q=1'));
        self::assertSame(['referer' => 'https://a.fr/?password=[Filtered]'], $scrubber->scrub(['referer' => 'https://a.fr/?password=1']));
    }

    public function testDroppedHeaders(): void
    {
        $scrubber = new Scrubber();

        foreach (['Authorization', 'Cookie', 'X-EE-Key', 'X-Forwarded-For', 'Proxy-Authorization'] as $header) {
            self::assertTrue($scrubber->isDroppedHeader($header), $header);
        }
        self::assertFalse($scrubber->isDroppedHeader('User-Agent'));
    }
}
