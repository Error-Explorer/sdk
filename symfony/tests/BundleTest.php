<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use ErrorExplorer\Client;
use ErrorExplorer\ErrorExplorer;
use ErrorExplorer\Event\Request as SdkRequest;
use ErrorExplorer\Options;
use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Support\Clock;
use ErrorExplorer\Symfony\Doctrine\BreadcrumbMiddleware;
use ErrorExplorer\Symfony\EventSubscriber\ErrorExplorerSubscriber;
use ErrorExplorer\Symfony\Monolog\BreadcrumbHandler;
use ErrorExplorer\Symfony\Tests\App\Kernel;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

final class BundleTest extends TestCase
{
    private FakeTransport $transport;
    private Client $client;

    protected function setUp(): void
    {
        ErrorExplorer::reset();
        $this->transport = new FakeTransport();
        $options = Options::fromArray(['key' => 'eek_'.str_repeat('A', 22), 'secret' => 'ees_'.str_repeat('B', 43), 'blocklist' => false]);
        $request = new SdkRequest(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/connexion', 'REMOTE_ADDR' => '198.51.100.7', 'HTTP_HOST' => 'boutique.example'], [], []);
        $this->client = new Client($options, $this->transport, new MemoryStore(), new Clock(), $request, false);
        // Installé avant le démarrage du noyau : l'initialisation du bundle le garde (ErrorExplorer::init est idempotent).
        ErrorExplorer::install($this->client);
    }

    protected function tearDown(): void
    {
        ErrorExplorer::reset();
    }

    public function testAnExceptionCaughtByTheKernelIsReportedOnce(): void
    {
        $response = $this->handle('/boom');
        self::assertSame(500, $response->getStatusCode());

        $events = $this->sent();
        self::assertCount(1, $events);
        self::assertSame('RuntimeException', $events[0]['exceptions'][0]['type']);
        self::assertSame(['type' => 'kernel.exception', 'handled' => false], $events[0]['exceptions'][0]['mechanism']);
        self::assertSame('boom', $events[0]['tags']['route'] ?? null);
    }

    public function testA404IsNotAnErrorAndIgnoredExceptionsStayQuiet(): void
    {
        self::assertSame(404, $this->handle('/missing')->getStatusCode());
        self::assertSame(500, $this->handle('/ignored')->getStatusCode());
        self::assertSame(200, $this->handle('/ok')->getStatusCode());

        self::assertSame([], $this->sent());
    }

    public function testConsoleErrorsAreReported(): void
    {
        $command = new Command('app:import');
        $this->subscriber()->onConsoleError(new ConsoleErrorEvent(new ArrayInput([]), new NullOutput(), new \LogicException('Fichier illisible'), $command));

        $events = $this->sent();
        self::assertSame(['console', 'app:import'], [$events[0]['exceptions'][0]['mechanism']['type'], $events[0]['tags']['command'] ?? null]);
    }

    public function testAMessageIsReportedOnlyWhenItWillNotBeRetried(): void
    {
        $envelope = new Envelope(new \stdClass());
        $failure = new HandlerFailedException($envelope, [new \RuntimeException('Paiement refusé')]);
        $retry = new WorkerMessageFailedEvent($envelope, 'async', $failure);
        $retry->setForRetry();
        $this->subscriber()->onMessageFailed($retry);
        self::assertSame([], $this->transport->events, 'Un nouvel essai est prévu');

        $this->client->scope()->setTag('commande', '42');
        $this->subscriber()->onMessageFailed(new WorkerMessageFailedEvent($envelope, 'async', $failure));
        self::assertCount(1, $this->transport->events, 'Envoyé dès la fin du message');
        self::assertSame(['RuntimeException', 'messenger'], [$this->transport->events[0]['exceptions'][0]['type'], $this->transport->events[0]['exceptions'][0]['mechanism']['type']]);
        self::assertSame([], $this->client->scope()->tags(), 'Le message suivant repart d’un contexte vide');
    }

    public function testSqlBreadcrumbsNeverCarryTheBoundValues(): void
    {
        $configuration = (new Configuration())->setMiddlewares([new BreadcrumbMiddleware()]);
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $db->executeQuery('SELECT ? AS secret', ['motdepasse-en-clair']);

        $crumbs = $this->client->scope()->breadcrumbs();
        self::assertSame('SELECT ? AS secret', end($crumbs)['message'] ?? null);
        self::assertStringNotContainsString('motdepasse', (string) json_encode($crumbs));
    }

    public function testLogsBecomeBreadcrumbsWithoutTheirContext(): void
    {
        $logger = new Logger('app', [new BreadcrumbHandler()]);
        $logger->debug('trop bavard');
        $logger->warning('Stock bas', ['email' => 'julie@example.fr']);

        $crumbs = $this->client->scope()->breadcrumbs();
        self::assertCount(1, $crumbs);
        self::assertSame(['log', 'app', 'Stock bas', 'warning'], [$crumbs[0]['type'], $crumbs[0]['category'] ?? null, $crumbs[0]['message'] ?? null, $crumbs[0]['level'] ?? null]);
        self::assertStringNotContainsString('julie', (string) json_encode($crumbs));
    }

    public function testTheBundleComputesTheSdkOptions(): void
    {
        $kernel = new Kernel(['release' => 'boutique@2.3.1']);
        $kernel->boot();
        $options = $kernel->getContainer()->getParameter('error_explorer.options');
        self::assertIsArray($options);
        self::assertSame(['production', 'boutique@2.3.1', 'error-explorer/symfony', ['vendor', 'var']], [$options['environment'], $options['release'], $options['sdk_name'], $options['in_app_exclude']]);
        self::assertArrayNotHasKey('endpoint', $options, 'Adresse par défaut du SDK');
        $kernel->shutdown();
    }

    public function testTheTwigFunctionWritesTheBrowserSdk(): void
    {
        $this->client->options()->publicKey = 'eepk_8hT2mWq4Lz7Nc1Rv5XbKjQ';
        $twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader(['base' => '<head>{{ error_explorer_script("abc") }}</head>']));
        $twig->addExtension(new \ErrorExplorer\Symfony\Twig\ErrorExplorerExtension());
        $html = $twig->render('base');
        self::assertStringStartsWith('<head><script nonce="abc">window.ErrorExplorerConfig={', $html);
        self::assertStringContainsString('eepk_8hT2mWq4Lz7Nc1Rv5XbKjQ', $html);
    }

    public function testTheBundleCanBeSwitchedOff(): void
    {
        $kernel = new Kernel(['enabled' => false]);
        $kernel->boot();
        self::assertFalse($kernel->getContainer()->has(ErrorExplorerSubscriber::class));
        $kernel->shutdown();
    }

    private function handle(string $path): \Symfony\Component\HttpFoundation\Response
    {
        $kernel = new Kernel();
        $response = $kernel->handle(Request::create($path), HttpKernelInterface::MAIN_REQUEST, true);
        $kernel->terminate(Request::create($path), $response);

        return $response;
    }

    private function subscriber(): ErrorExplorerSubscriber
    {
        return new ErrorExplorerSubscriber();
    }

    /** @return list<array<string, mixed>> */
    private function sent(): array
    {
        $this->client->flush();

        return array_values(array_filter($this->transport->events, static fn (array $e): bool => 'error' === ($e['type'] ?? null)));
    }
}
