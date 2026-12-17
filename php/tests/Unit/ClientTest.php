<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Unit;

use ErrorExplorer\Client;

use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Tests\Support\Factory;
use ErrorExplorer\Tests\Support\FakeClock;
use ErrorExplorer\Tests\Support\FakeTransport;
use ErrorExplorer\Transport\Response;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    protected function setUp(): void
    {
        Factory::$logs = [];
    }

    public function testWebRequestSendsOnlyAtTheEnd(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport, Factory::request());

        $id = $client->captureException(new \RuntimeException('Four en panne'));
        self::assertNotNull($id);
        self::assertSame([], $transport->requests);

        $client->finish();
        $events = $transport->events();
        self::assertCount(1, $events);
        self::assertSame($id, $events[0]['event_id']);
        self::assertSame('45.146.164.110', $events[0]['request']['ip']);
    }

    public function testWebRequestRetriesOnceAfterOneSecond(): void
    {
        $transport = (new FakeTransport())->willRespond(new Response(503), new Response(503));
        $clock = new FakeClock();
        $client = Factory::client($transport, Factory::request(), ['blocklist' => false], null, $clock);

        $client->captureMessage('Stock épuisé', 'warning');
        $client->finish();

        self::assertCount(2, $transport->requests);
        self::assertSame([1.0], $clock->sleeps);
        self::assertSame($transport->envelope(0)['events'][0]['event_id'], $transport->envelope(1)['events'][0]['event_id']);
        self::assertStringContainsString('non envoyé', Factory::$logs[0]);
    }

    public function testCommandLineSendsAtOnceAndRetriesWithBackoff(): void
    {
        $transport = (new FakeTransport())->willRespond(new Response(0), new Response(0));
        $clock = new FakeClock();
        $client = Factory::client($transport, null, [], null, $clock);

        $client->captureMessage('Import interrompu', 'error');
        self::assertCount(1, $transport->requests);

        // Avant 1 s, le renvoi attend ; après, il part avec le même event_id.
        $client->flush();
        self::assertCount(1, $transport->requests);
        $clock->time += 1;
        $client->flush();
        self::assertCount(2, $transport->requests);
        // Deuxième échec de suite : envois coupés 30 s, sans user les renvois.
        $clock->time += 2;
        $client->flush();
        self::assertCount(2, $transport->requests);
        $clock->time += 30;
        $client->flush();
        self::assertCount(3, $transport->requests);
        self::assertSame($transport->envelope(0)['events'][0]['event_id'], $transport->envelope(2)['events'][0]['event_id']);
    }

    public function testOutageIsSharedBetweenProcesses(): void
    {
        $transport = (new FakeTransport())->willRespond(new Response(0), new Response(503));
        $clock = new FakeClock();
        $store = new MemoryStore();
        $first = Factory::client($transport, Factory::request(), ['blocklist' => false], $store, $clock);
        $first->captureMessage('Panne', 'error');
        $first->finish();
        self::assertCount(2, $transport->requests, 'une tentative et un renvoi');

        // Requête suivante d'un autre processus : rien n'est tenté pendant la coupure.
        $next = Factory::client($transport, Factory::request(), ['blocklist' => false], $store, $clock);
        $next->captureMessage('Panne encore', 'error');
        $next->finish();
        self::assertCount(2, $transport->requests);
        self::assertSame([1.0], $clock->sleeps);
    }

    public function testAbandonedEventsAreCountedInTheNextOne(): void
    {
        $transport = (new FakeTransport())->willRespond(...array_fill(0, 6, new Response(0)));
        $clock = new FakeClock();
        $client = Factory::client($transport, null, [], null, $clock);

        $client->captureMessage('Import interrompu', 'error');
        for ($i = 0; $i < 5; ++$i) {
            $clock->time += 700;
            $client->flush();
        }
        // Sixième échec : abandonné, compté dans l'événement suivant.
        $clock->time += 700;
        $client->captureMessage('Import repris', 'info');
        $last = $transport->envelope(\count($transport->requests) - 1)['events'];

        self::assertSame('Import repris', $last[0]['message']);
        self::assertSame(1, $last[0]['extra']['dropped']);
    }

    public function testSameWarningOncePerMinute(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClock();
        $client = Factory::client($transport, null, [], null, $clock);

        for ($i = 0; $i < 500; ++$i) {
            $client->captureError(\E_WARNING, 'Undefined variable $prix', '/srv/app/panier.php', 12, [], 'error_handler');
        }
        $clock->time += 61;
        $client->captureError(\E_WARNING, 'Undefined variable $prix', '/srv/app/panier.php', 12, [], 'error_handler');

        self::assertCount(2, $transport->events());
        $event = $transport->events()[0];
        self::assertSame('warning', $event['level']);
        self::assertSame('Warning', $event['exceptions'][0]['type']);
        self::assertSame(['type' => 'error_handler', 'handled' => true], $event['exceptions'][0]['mechanism']);
    }

    public function testSameExceptionCapturedOnce(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport);
        $e = new \LogicException('déjà vue');

        self::assertNotNull($client->captureException($e));
        self::assertNull($client->captureException($e, 'exception_handler', false));
        self::assertCount(1, $transport->events());
    }

    public function testBeforeSendCanDropOrChange(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport, null, ['before_send' => static function (array $event): ?array {
            if ('secret' === ($event['message'] ?? null)) {
                return null;
            }
            $event['tags'] = ['equipe' => 'boutique'];

            return $event;
        }]);

        self::assertNull($client->captureMessage('secret'));
        $client->captureMessage('visible');

        self::assertCount(1, $transport->events());
        self::assertSame(['equipe' => 'boutique'], $transport->events()[0]['tags']);
    }

    /** §6.1 : le nom du contexte `session` (identifiant anonyme) n'est pas filtré, ce qu'il contient l'est. */
    public function testSessionContextKeepsItsNameButNotItsSecrets(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport);
        $client->scope()->setContext('session', ['id' => 'v-8f2c', 'token' => 'abc']);
        $client->scope()->setContext('app', ['session' => 'abc']);
        $client->scope()->setExtra('session', 'abc');

        $client->captureMessage('visible');

        $event = $transport->events()[0];
        self::assertSame(['id' => 'v-8f2c', 'token' => '[Filtered]'], $event['contexts']['session']);
        self::assertSame(['session' => '[Filtered]'], $event['contexts']['app']);
        self::assertSame(['session' => '[Filtered]'], $event['extra']);
    }

    public function testDisabledWithoutKey(): void
    {
        $transport = new FakeTransport();
        $client = Factory::client($transport, Factory::request(), ['key' => '', 'secret' => '']);

        self::assertNull($client->captureMessage('rien'));
        $client->signal('not_found', 404);
        $client->finish();
        self::assertSame([], $transport->requests);
    }

    public function testNotFoundAtShutdownBecomesASignal(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClock();
        $store = new MemoryStore();
        $client = Factory::client($transport, Factory::request(['REQUEST_URI' => '/.env']), ['blocklist' => false], $store, $clock);

        $client->signal('not_found', 404);
        $client->finish();
        self::assertSame([], $transport->requests, 'la fenêtre de 60 s est encore ouverte');

        $clock->time += 60;
        $later = Factory::client($transport, Factory::request(), ['blocklist' => false], $store, $clock);
        $later->finish();

        $events = $transport->events();
        self::assertCount(1, $events);
        self::assertSame('security', $events[0]['type']);
        self::assertSame('not_found', $events[0]['signal']);
        self::assertSame('/.env', $events[0]['samples'][0]['path']);
        self::assertSame(404, $events[0]['samples'][0]['status']);
    }

    public function testTheStatusDecidedByTheApplicationWinsOverARedirect(): void
    {
        // WordPress juge la page introuvable, puis redirige vers « /.env/ » : le scanner reçoit un 301.
        $transport = new FakeTransport();
        $clock = new FakeClock();
        $store = new MemoryStore();
        // Client non différé : l'arrêt envoie tout de suite, sans fonction d'arrêt laissée au processus de test.
        $client = new Client(Factory::options(['blocklist' => false]), $transport, $store, $clock, Factory::request(['REQUEST_URI' => '/.env']), false);
        $client->setResponseStatus(404);
        $client->setResponseStatus(42);
        $client->shutdown();
        $client->finish();

        $clock->time += 60;
        Factory::client($transport, Factory::request(), ['blocklist' => false], $store, $clock)->finish();
        $events = $transport->events();
        self::assertCount(1, $events);
        self::assertSame(['not_found', 404], [$events[0]['signal'], $events[0]['samples'][0]['status']]);
    }
}
