<?php

declare(strict_types=1);

namespace ErrorExplorer\Tests\Conformance;

use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Tests\Fixtures\Catalogue;
use ErrorExplorer\Tests\Support\Factory;
use ErrorExplorer\Tests\Support\FakeClock;
use ErrorExplorer\Tests\Support\FakeTransport;
use ErrorExplorer\Transport\Sender;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/**
 * Niveau `schema` des cas de conformité (spec/conformite) : tout ce que produit le SDK est valide pour le
 * schéma du protocole, et la signature est celle que vérifie `ingest.`.
 */
final class ConformanceTest extends TestCase
{
    private const SPEC = __DIR__.'/../../../spec';
    private const SCHEMA_ID = 'https://ingest.error-explorer.eu/schema/v1/envoi.json';

    public function testSignaturesOfTheConformanceCases(): void
    {
        $cases = self::cases();
        $checked = 0;
        foreach ($cases['cas'] as $case) {
            $request = $case['requete'];
            $signed = $request['signe_avec'] ?? null;
            if (!\is_array($signed) || 'secret' !== $signed['secret'] || $signed['chemin'] !== $request['chemin']) {
                continue;
            }
            $clock = new FakeClock((float) $request['entetes']['X-EE-Timestamp']);
            $sender = new Sender(Factory::options(['endpoint' => 'https://ingest.error-explorer.eu']), new FakeTransport(), new MemoryStore(), $clock, static function (): void {
            });
            $headers = $sender->sign($request['methode'], $request['chemin'], $request['corps'] ?? '');

            self::assertSame($request['entetes']['X-EE-Signature'], $headers['X-EE-Signature'], $case['id']);
            ++$checked;
        }
        self::assertGreaterThan(20, $checked);
    }

    public function testValidCasesOfTheSpecPassTheSchema(): void
    {
        foreach (self::cases()['cas'] as $case) {
            if ('E' === $case['id'][0]) {
                $this->assertValid($case['requete']['corps'], $case['id']);
            }
        }
    }

    public function testEverythingTheSdkProducesPassesTheSchema(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClock();
        $request = Factory::request([
            'REQUEST_URI' => '/produits?id=1%27%20OR%20%271%27%3D%271&token=abc',
            'HTTP_AUTHORIZATION' => 'Bearer x',
            'HTTP_COOKIE' => 'PHPSESSID=1',
            'HTTP_X_EE_KEY' => 'eek_x',
            'HTTP_REFERER' => 'https://boulangerie-martin.fr/?password=1',
        ], ['id' => "1' OR '1'='1", 'token' => 'abc', 'filtres' => ['prix' => ['min' => 2]], 'liste' => ['a', 'b']]);
        $client = Factory::client($transport, $request, ['send_pii' => true, 'commit' => str_repeat('ab', 20), 'blocklist' => false], new MemoryStore(), $clock);

        $scope = $client->scope();
        $scope->setUser(['id' => 42, 'email' => 'client@example.test', 'username' => 'martin']);
        $scope->setTag('boutique', 'centre-ville');
        $scope->setTag('clé invalide', 'ignorée');
        $scope->setContext('panier', ['articles' => 3]);
        $scope->setExtra('profond', ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => 1]]]]]]);
        $scope->setExtra('objet', new \ArrayObject());
        $scope->setExtra('flottant', \INF);
        $scope->setExtra('binaire', "\xff\xfe");
        $scope->setFingerprint(['{{ default }}', 'paiement']);
        $scope->addBreadcrumb(['type' => 'http', 'category' => 'api', 'message' => 'GET /stock', 'data' => ['url' => 'https://api.test/?api_key=1', 'status' => 200]]);
        $scope->addBreadcrumb(['type' => 'inconnu', 'message' => '']);

        try {
            (new Catalogue())->find(12);
        } catch (\RuntimeException $e) {
            $client->captureException(new \LogicException('Commande impossible', 0, $e));
        }
        $client->captureMessage(str_repeat('é', 12000), 'warning');
        $client->captureMessage('', 'debug');
        $client->captureError(\E_WARNING, 'Undefined variable $prix', __FILE__, __LINE__, debug_backtrace(), 'error_handler');
        $client->captureError(\E_ERROR, 'Allowed memory size exhausted', __FILE__, 10, [], 'shutdown');
        $client->signal('not_found', 404);
        $client->authFailure('alice@example.test');
        $client->signal('blocked', 403);
        $clock->time += 60;
        $client->finish();

        $envelope = $transport->envelope();
        $this->assertValid((string) json_encode($envelope), 'enveloppe du SDK');
        self::assertCount(8, $envelope['events']);

        $error = $envelope['events'][0];
        self::assertSame(['LogicException', 'RuntimeException'], array_column($error['exceptions'], 'type'));
        self::assertSame('https://boulangerie-martin.fr/produits?id=1%27%20OR%20%271%27%3D%271&token=[Filtered]', $error['request']['url']);
        self::assertSame("1' OR '1'='1", $error['request']['query']['id']);
        self::assertSame('[Filtered]', $error['request']['query']['token']);
        $headers = array_keys($error['request']['headers']);
        sort($headers);
        self::assertSame(['Host', 'Referer', 'User-Agent'], $headers);
        self::assertSame('https://boulangerie-martin.fr/?password=[Filtered]', $error['request']['headers']['Referer']);
        self::assertSame(['id' => '42', 'email' => 'client@example.test', 'username' => 'martin'], $error['user']);
        self::assertSame(['boutique' => 'centre-ville'], $error['tags']);
        self::assertSame('[Depth exceeded]', $error['extra']['profond']['a']['b']['c']['d']);
        self::assertSame('https://api.test/?api_key=[Filtered]', $error['breadcrumbs'][0]['data']['url']);
        self::assertSame('default', $error['breadcrumbs'][1]['type']);
        self::assertSame(10000, mb_strlen($envelope['events'][1]['message']));
        self::assertSame('fatal', $envelope['events'][4]['level']);
        self::assertSame(['not_found', 'auth_failure', 'blocked'], array_column(\array_slice($envelope['events'], 5), 'signal'));
    }

    private function assertValid(string $json, string $label): void
    {
        $validator = new Validator();
        $resolver = $validator->resolver();
        self::assertNotNull($resolver);
        $resolver->registerFile(self::SCHEMA_ID, self::SPEC.'/schema/envoi.schema.json');
        $result = $validator->validate(json_decode($json, false), self::SCHEMA_ID);
        $error = $result->error();

        self::assertTrue($result->isValid(), $label.' : '.(null === $error ? '' : (string) json_encode((new ErrorFormatter())->format($error), \JSON_UNESCAPED_UNICODE)));
    }

    /** @return array{cas: list<array<string, mixed>>} */
    private static function cases(): array
    {
        /** @var array{cas: list<array<string, mixed>>} $cases */
        $cases = json_decode((string) file_get_contents(self::SPEC.'/conformite/cas.json'), true, 512, \JSON_THROW_ON_ERROR);

        return $cases;
    }
}
