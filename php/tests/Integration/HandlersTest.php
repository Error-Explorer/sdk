<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Integration;

use PHPUnit\Framework\TestCase;

final class HandlersTest extends TestCase
{
    public function testWarningsAreCapturedAndExecutionContinues(): void
    {
        [$code, $out, $events] = $this->execute('warning');

        self::assertSame(0, $code);
        self::assertStringContainsString('suite', $out);
        self::assertSame(['User warning'], array_column($events[0]['exceptions'], 'type'));
        self::assertSame('Stock bas', $events[0]['exceptions'][0]['value']);
        $frame = $events[0]['exceptions'][0]['stacktrace']['frames'][0];
        self::assertSame('tests/Integration/scenario.php', $frame['filename']);
        self::assertSame("        trigger_error('Stock bas', \\E_USER_WARNING);", $frame['context_line']);
        self::assertCount(1, $events, 'l\'erreur masquée par @ n\'est pas remontée');
    }

    public function testPreviousHandlerIsStillCalled(): void
    {
        [, $out, $events] = $this->execute('previous');

        self::assertStringContainsString('gestionnaire précédent : Stock bas', $out);
        self::assertCount(1, $events);
    }

    public function testUncaughtExceptionKeepsPhpBehaviour(): void
    {
        [$code, $out, $events] = $this->execute('uncaught');

        self::assertSame(255, $code);
        self::assertStringContainsString('Uncaught DomainException: Paiement refusé', $out);
        self::assertCount(1, $events, 'pas une seconde fois comme erreur fatale');
        self::assertSame('DomainException', $events[0]['exceptions'][0]['type']);
        self::assertSame(['type' => 'exception_handler', 'handled' => false], $events[0]['exceptions'][0]['mechanism']);
    }

    public function testMemoryExhaustionIsCapturedAtShutdown(): void
    {
        // Certaines versions compilées de PHP (paquets Ubuntu de PHP 7.4 à 8.1, par exemple) n'appellent aucune fonction
        // d'arrêt après un épuisement de mémoire : rien ne peut alors le remonter, SDK ou pas.
        $probe = escapeshellarg(\PHP_BINARY).' -d memory_limit=32M -d display_errors=0 -r '.escapeshellarg('register_shutdown_function(function () { echo "arret"; }); $d = []; for ($i = 0; $i < 100; ++$i) { $d[] = str_repeat("x", 1048576); }');
        exec($probe, $probeOutput);
        if (!\in_array('arret', $probeOutput, true)) {
            self::markTestSkipped('Ce PHP n’appelle pas les fonctions d’arrêt après un épuisement de mémoire.');
        }

        [$code, , $events] = $this->execute('memory');

        self::assertSame(255, $code);
        self::assertCount(1, $events);
        self::assertSame('fatal', $events[0]['level']);
        self::assertSame('Fatal error', $events[0]['exceptions'][0]['type']);
        self::assertStringContainsString('Allowed memory size', $events[0]['exceptions'][0]['value']);
        self::assertSame(['type' => 'shutdown', 'handled' => false], $events[0]['exceptions'][0]['mechanism']);
    }

    /** @return array{int, string, list<array<string, mixed>>} */
    private function execute(string $scenario): array
    {
        $output = tempnam(sys_get_temp_dir(), 'ee-scenario-');
        self::assertIsString($output);
        $command = escapeshellarg(\PHP_BINARY).' -d display_errors=stderr -d log_errors=0 '.escapeshellarg(__DIR__.'/scenario.php').' '.escapeshellarg($scenario).' '.escapeshellarg($output).' 2>&1';
        exec($command, $lines, $code);
        $events = [];
        foreach (file($output, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $envelope = json_decode($line, true);
            foreach (\is_array($envelope) ? $envelope['events'] : [] as $event) {
                $events[] = $event;
            }
        }
        unlink($output);

        return [$code, implode("\n", $lines), $events];
    }
}
