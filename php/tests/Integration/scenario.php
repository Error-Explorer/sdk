<?php

declare(strict_types=1);

/*
 * Lancé dans un processus à part par HandlersTest : les gestionnaires installés ici sont les vrais.
 * Usage : php scenario.php <scénario> <fichier de sortie>
 */

use ErrorExplorer\Client;
use ErrorExplorer\ErrorExplorer;
use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Support\Clock;
use ErrorExplorer\Tests\Support\Factory;
use ErrorExplorer\Transport\Response;
use ErrorExplorer\Transport\Transport;

require __DIR__.'/../../vendor/autoload.php';

[, $scenario, $output] = array_map('strval', (array) ($_SERVER['argv'] ?? []));

$transport = new class($output) implements Transport {
    private string $output;

    public function __construct(string $output)
    {
        $this->output = $output;
    }

    public function request(string $method, string $url, array $headers, string $body): Response
    {
        if (($headers['Content-Encoding'] ?? null) === 'gzip') {
            $body = (string) gzdecode($body);
        }
        file_put_contents($this->output, $body."\n", \FILE_APPEND);

        return new Response(202);
    }
};

if ('previous' === $scenario) {
    set_error_handler(static function (int $type, string $message): bool {
        echo 'gestionnaire précédent : '.$message."\n";

        return true;
    });
}

ErrorExplorer::install(new Client(Factory::options(), $transport, new MemoryStore(), new Clock(), null, false));

switch ($scenario) {
    case 'warning':
    case 'previous':
        trigger_error('Stock bas', \E_USER_WARNING);
        @trigger_error('masquée', \E_USER_WARNING);
        echo "suite\n";
        break;
    case 'uncaught':
        throw new DomainException('Paiement refusé');
    case 'memory':
        ini_set('memory_limit', '32M');
        $data = [];
        for ($i = 0; $i < 1000; ++$i) {
            $data[] = str_repeat('x', 1048576);
        }
}
