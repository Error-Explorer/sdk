<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony;

use Doctrine\DBAL\Driver\Middleware as DbalMiddleware;
use ErrorExplorer\ErrorExplorer;
use ErrorExplorer\Symfony\Doctrine\BreadcrumbMiddleware;
use ErrorExplorer\Symfony\EventSubscriber\ErrorExplorerSubscriber;
use ErrorExplorer\Symfony\Monolog\BreadcrumbHandler;
use ErrorExplorer\Symfony\Twig\ErrorExplorerExtension;
use Twig\Extension\AbstractExtension;
use Monolog\Handler\AbstractProcessingHandler;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Bundle Symfony d'Error Explorer, construit sur le SDK PHP. Le SDK s'initialise au démarrage du noyau : la liste de
 * blocage s'applique avant le routage, et les erreurs PHP de tout le code sont vues. Le bundle ajoute ce que seul
 * Symfony sait : les exceptions attrapées par le noyau, la console et Messenger, les échecs de connexion du composant
 * Security, le statut décidé par l'application, la personne connectée, les requêtes SQL et les journaux dans le fil
 * d'Ariane.
 *
 *     # config/packages/error_explorer.yaml
 *     error_explorer:
 *         key: '%env(ERROR_EXPLORER_KEY)%'
 *         secret: '%env(ERROR_EXPLORER_SECRET)%'
 */
final class ErrorExplorerBundle extends AbstractBundle
{
    public const VERSION = '0.1.0';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('enabled')->defaultTrue()->info('false pour ne rien installer (tests, par exemple).')->end()
                ->scalarNode('key')->defaultValue('')->info('Identifiant de clé du site (eek_…).')->end()
                ->scalarNode('secret')->defaultValue('')->info('Secret de signature (ees_…), à garder dans une variable d’environnement.')->end()
                ->scalarNode('public_key')->defaultNull()->info('Clé publique (eepk_…) du SDK navigateur, pour {{ error_explorer_script() }}.')->end()
                ->scalarNode('endpoint')->defaultNull()->end()
                ->scalarNode('environment')->defaultNull()->info('Par défaut : production pour « prod », development pour « dev », sinon le nom de l’environnement Symfony.')->end()
                ->scalarNode('release')->defaultNull()->end()
                ->scalarNode('commit')->defaultNull()->end()
                ->arrayNode('trusted_proxies')->scalarPrototype()->end()->defaultValue([])->info('Adresses ou plages des proxys : les mêmes que framework.trusted_proxies.')->end()
                ->enumNode('forwarded_header')->values(['x-forwarded-for', 'forwarded'])->defaultValue('x-forwarded-for')->end()
                ->booleanNode('send_pii')->defaultFalse()->info('Envoie aussi l’identifiant de connexion (souvent l’adresse e-mail) de la personne connectée.')->end()
                ->arrayNode('ignore_exceptions')->scalarPrototype()->end()->defaultValue([])->info('Classes d’exceptions à ne jamais remonter (et leurs sous-classes).')->end()
                ->booleanNode('sql_breadcrumbs')->defaultTrue()->info('Requêtes SQL (sans leurs valeurs) dans le fil d’Ariane, si Doctrine DBAL 4 est installé.')->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->parameters()->set('error_explorer.enabled', $config['enabled']);
        $container->parameters()->set('error_explorer.options', self::sdkOptions($config, $builder->getParameter('kernel.environment'), $builder->getParameter('kernel.project_dir')));
        if (true !== $config['enabled']) {
            return;
        }
        $services = $container->services();
        $services->set(ErrorExplorerSubscriber::class)
            ->args([
                $config['ignore_exceptions'],
                $config['send_pii'],
                new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->tag('kernel.event_subscriber');
        if (class_exists(AbstractExtension::class)) {
            $services->set(ErrorExplorerExtension::class)->tag('twig.extension');
        }
        if (class_exists(AbstractProcessingHandler::class)) {
            // À brancher dans monolog.yaml : { type: service, id: ErrorExplorer\Symfony\Monolog\BreadcrumbHandler }
            $services->set(BreadcrumbHandler::class);
        }
        if (true === $config['sql_breadcrumbs'] && interface_exists(DbalMiddleware::class)) {
            $services->set(BreadcrumbMiddleware::class)->tag('doctrine.middleware');
        }
    }

    public function boot(): void
    {
        if (null === $this->container || true !== $this->container->getParameter('error_explorer.enabled')) {
            return;
        }
        /** @var array<string, mixed> $options */
        $options = $this->container->getParameter('error_explorer.options');
        ErrorExplorer::init($options);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function sdkOptions(array $config, mixed $kernelEnvironment, mixed $projectDir): array
    {
        $env = \is_string($kernelEnvironment) ? $kernelEnvironment : 'prod';
        $options = [
            'key' => $config['key'],
            'secret' => $config['secret'],
            'environment' => $config['environment'] ?? (['prod' => 'production', 'dev' => 'development'][$env] ?? $env),
            'trusted_proxies' => $config['trusted_proxies'],
            'forwarded_header' => $config['forwarded_header'],
            'send_pii' => $config['send_pii'],
            'project_root' => \is_string($projectDir) ? $projectDir : null,
            'in_app_exclude' => ['vendor', 'var'],
            'sdk_name' => 'error-explorer/symfony',
            'sdk_version' => self::VERSION,
        ];
        foreach (['endpoint', 'release', 'commit', 'public_key'] as $name) {
            if (null !== $config[$name] && '' !== $config[$name]) {
                $options[$name] = $config[$name];
            }
        }

        return $options;
    }
}
