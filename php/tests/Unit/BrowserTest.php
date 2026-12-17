<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Browser;
use ErrorExplorer\Client;
use ErrorExplorer\ErrorExplorer;
use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Tests\Support\Factory;
use ErrorExplorer\Tests\Support\FakeClock;
use ErrorExplorer\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;

final class BrowserTest extends TestCase
{
    private const KEY = 'eepk_8hT2mWq4Lz7Nc1Rv5XbKjQ';

    protected function tearDown(): void
    {
        ErrorExplorer::reset();
    }

    public function testNothingWithoutAPublicKey(): void
    {
        self::assertSame('', Browser::script([]));
        self::assertSame('', Browser::script(['key' => 'eek_4Gq7Zt2mNw8xR1pLk9VbYc']), 'jamais l’identifiant de clé serveur dans une page');
        self::assertSame('', ErrorExplorer::browserScript(), 'sans client installé');
    }

    public function testTheConfigurationCannotCloseTheScriptTag(): void
    {
        $html = Browser::script(['key' => self::KEY, 'release' => '</script><script>alert(1)</script>'], 'n0nce"x');

        self::assertSame(2, substr_count($html, '</script>'), 'seulement les deux balises fermantes du SDK');
        self::assertStringContainsString('</script>', $html);
        self::assertStringStartsWith('<script nonce="n0nce&quot;x">window.ErrorExplorerConfig={"key":"'.self::KEY.'"', $html);
        self::assertStringContainsString('window.ErrorExplorer', $html, 'le SDK est écrit dans la page');
    }

    public function testTheSdkOptionsAreReused(): void
    {
        $client = new Client(Factory::options(['public_key' => self::KEY, 'release' => 'boutique@2.3.1', 'environment' => 'staging']), new FakeTransport(), new MemoryStore(), new FakeClock(), null, false);
        ErrorExplorer::install($client);

        $html = ErrorExplorer::browserScript(['endpoint' => 'https://ingest.example']);
        self::assertStringContainsString('"key":"'.self::KEY.'"', $html);
        self::assertStringContainsString('"endpoint":"https://ingest.example"', $html, 'l’adresse vue du navigateur l’emporte');
        self::assertStringContainsString('"environment":"staging","release":"boutique@2.3.1"', $html);
    }
}
