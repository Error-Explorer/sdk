<?php

declare(strict_types=1);

namespace ErrorExplorer\Laravel\Tests;

use ErrorExplorer\Client;
use ErrorExplorer\ErrorExplorer;
use ErrorExplorer\Event\Request as SdkRequest;
use ErrorExplorer\Laravel\ErrorExplorerServiceProvider;
use ErrorExplorer\Options;
use ErrorExplorer\Storage\MemoryStore;
use Illuminate\Auth\Events\Failed;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Orchestra\Testbench\TestCase;

final class ProviderTest extends TestCase
{
    private FakeTransport $transport;
    private Client $client;
    private MemoryStore $store;
    private FakeClock $clock;

    protected function setUp(): void
    {
        ErrorExplorer::reset();
        $this->transport = new FakeTransport();
        $this->store = new MemoryStore();
        $options = Options::fromArray(['key' => 'eek_'.str_repeat('A', 22), 'secret' => 'ees_'.str_repeat('B', 43), 'blocklist' => false]);
        $request = new SdkRequest(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/login', 'REMOTE_ADDR' => '198.51.100.7', 'HTTP_HOST' => 'boutique.example'], [], []);
        $this->clock = new FakeClock();
        $this->client = new Client($options, $this->transport, $this->store, $this->clock, $request, false);
        // Installé avant l'application : l'initialisation du fournisseur le garde (ErrorExplorer::init est idempotent).
        ErrorExplorer::install($this->client);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ErrorExplorer::reset();
    }

    protected function getPackageProviders($app): array
    {
        return [ErrorExplorerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('error-explorer.key', 'eek_'.str_repeat('A', 22));
        $app['config']->set('error-explorer.secret', 'ees_'.str_repeat('B', 43));
    }

    protected function defineRoutes($router): void
    {
        Route::get('/boom', static function (): never {
            throw new \RuntimeException('Panier introuvable pour la commande 42');
        })->name('panier');
        Route::get('/missing', static function (): never {
            abort(404);
        });
        Route::get('/invalid', static function (): never {
            throw ValidationException::withMessages(['email' => 'invalide']);
        });
    }

    public function testAReportedExceptionIsSentOnceWithItsRoute(): void
    {
        $this->get('/boom')->assertStatus(500);

        $events = $this->sent();
        self::assertCount(1, $events);
        self::assertSame(['RuntimeException', 'http'], [$events[0]['exceptions'][0]['type'], $events[0]['exceptions'][0]['mechanism']['type']]);
        self::assertSame('panier', $events[0]['tags']['route'] ?? null);
    }

    public function testWhatLaravelDoesNotReportStaysQuiet(): void
    {
        $this->get('/missing')->assertStatus(404);
        $this->get('/invalid')->assertStatus(302);

        self::assertSame([], $this->sent());
    }

    public function testALoginFailureIsCountedWithoutSendingTheAccount(): void
    {
        Event::dispatch(new Failed('web', null, ['email' => 'julie@example.fr', 'password' => 'mauvais']));
        $this->client->finish();
        $this->clock->time += 61;
        $this->client->finish();

        $signals = array_values(array_filter($this->transport->events, static fn (array $e): bool => 'security' === ($e['type'] ?? null)));
        self::assertSame(['auth_failure', 1, '198.51.100.7'], [$signals[0]['signal'] ?? null, $signals[0]['count'] ?? null, $signals[0]['ip'] ?? null]);
        self::assertStringNotContainsString('julie', (string) json_encode($this->transport->events));
    }

    public function testEachJobStartsFromAnEmptyContextAndIsSentRightAway(): void
    {
        $job = $this->createMock(Job::class);
        $job->method('resolveName')->willReturn('App\\Jobs\\EnvoyerFacture');
        Event::dispatch(new JobProcessing('redis', $job));
        $this->client->captureMessage('Facture envoyée en retard', 'warning');
        Event::dispatch(new JobProcessed('redis', $job));

        self::assertCount(1, $this->transport->events, 'Envoyé dès la fin de la tâche');
        self::assertSame('App\\Jobs\\EnvoyerFacture', $this->transport->events[0]['tags']['job'] ?? null);
        self::assertSame([], $this->client->scope()->tags());
    }

    public function testQueriesAndLogsBecomeBreadcrumbsWithoutValuesOrContext(): void
    {
        DB::select('select ? as secret', ['motdepasse-en-clair']);
        Log::debug('trop bavard');
        Log::warning('Stock bas', ['email' => 'julie@example.fr']);

        $crumbs = $this->client->scope()->breadcrumbs();
        $text = (string) json_encode($crumbs);
        self::assertStringContainsString('select ? as secret', $text);
        self::assertStringContainsString('Stock bas', $text);
        self::assertStringNotContainsString('motdepasse', $text);
        self::assertStringNotContainsString('julie', $text);
        self::assertStringNotContainsString('trop bavard', $text);
    }

    public function testTheBladeDirectiveWritesTheBrowserSdk(): void
    {
        $this->client->options()->publicKey = 'eepk_8hT2mWq4Lz7Nc1Rv5XbKjQ';
        $html = \Illuminate\Support\Facades\Blade::render('<head>@errorExplorer(\'abc\')</head>');

        self::assertStringStartsWith('<head><script nonce="abc">window.ErrorExplorerConfig={', $html);
        self::assertStringContainsString('eepk_8hT2mWq4Lz7Nc1Rv5XbKjQ', $html);
    }

    /** @return list<array<string, mixed>> */
    private function sent(): array
    {
        $this->client->flush();

        return array_values(array_filter($this->transport->events, static fn (array $e): bool => 'error' === ($e['type'] ?? null)));
    }
}
