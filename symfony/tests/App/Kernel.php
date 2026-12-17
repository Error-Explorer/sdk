<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony\Tests\App;

use ErrorExplorer\Symfony\ErrorExplorerBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/** Application minimale : une page qui marche, une qui plante, une introuvable. */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** @param array<string, mixed> $bundleConfig */
    public function __construct(private readonly array $bundleConfig = [])
    {
        parent::__construct('prod', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new ErrorExplorerBundle();
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/ee-symfony-tests/'.md5((string) json_encode($this->bundleConfig)).'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/ee-symfony-tests/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'secret' => 'essai', 'http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => true]]);
        $container->extension('error_explorer', $this->bundleConfig + [
            'key' => 'eek_'.str_repeat('A', 22),
            'secret' => 'ees_'.str_repeat('B', 43),
            'ignore_exceptions' => [\DomainException::class],
        ]);
        $container->services()->set('logger', \Psr\Log\NullLogger::class);
        $container->services()->set(Controller::class)->public()->autowire()->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('ok', '/ok')->controller([Controller::class, 'ok']);
        $routes->add('boom', '/boom')->controller([Controller::class, 'boom']);
        $routes->add('missing', '/missing')->controller([Controller::class, 'missing']);
        $routes->add('ignored', '/ignored')->controller([Controller::class, 'ignored']);
    }
}

final class Controller
{
    public function ok(): Response
    {
        return new Response('ok');
    }

    public function boom(): Response
    {
        throw new \RuntimeException('Panier introuvable pour la commande 42');
    }

    public function missing(): Response
    {
        throw new NotFoundHttpException('Produit inconnu');
    }

    public function ignored(): Response
    {
        throw new \DomainException('Déjà traité');
    }
}
