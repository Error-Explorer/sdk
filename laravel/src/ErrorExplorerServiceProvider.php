<?php

declare(strict_types=1);

namespace ErrorExplorer\Laravel;

use ErrorExplorer\ErrorExplorer;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;

/**
 * Paquet Laravel d'Error Explorer, construit sur le SDK PHP. Le SDK s'initialise à l'enregistrement du fournisseur : la
 * liste de blocage s'applique avant le routage. Le paquet ajoute ce que seul Laravel sait : les exceptions qu'il
 * rapporte (en respectant dontReport), la console et les files, les échecs de connexion, le statut décidé, la personne
 * connectée, les requêtes SQL et les journaux dans le fil d'Ariane.
 */
final class ErrorExplorerServiceProvider extends ServiceProvider
{
    public const VERSION = '0.1.0';

    private bool $inJob = false;
    private bool $inRequest = false;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/error-explorer.php', 'error-explorer');
        if ($this->enabled()) {
            ErrorExplorer::init($this->sdkOptions());
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/error-explorer.php' => $this->app->configPath('error-explorer.php')], 'error-explorer-config');
        }
        if (!$this->enabled()) {
            return;
        }
        $this->reportExceptions();
        // @errorExplorer, ou @errorExplorer($nonce) avec une politique CSP : le SDK navigateur dans le <head>.
        $this->callAfterResolving('blade.compiler', static function (BladeCompiler $blade): void {
            $blade->directive('errorExplorer', static fn (string $nonce): string => '<?php echo \\ErrorExplorer\\ErrorExplorer::browserScript([], '.('' === trim($nonce) ? 'null' : $nonce).'); ?>');
        });

        /** @var Dispatcher $events */
        $events = $this->app->make(Dispatcher::class);
        // Échec de connexion : le compte visé sert seulement à compter les comptes différents, jamais envoyé.
        $events->listen(Failed::class, static function (Failed $event): void {
            $account = $event->credentials['email'] ?? $event->credentials['username'] ?? $event->credentials['login'] ?? null;
            ErrorExplorer::authFailure(\is_string($account) ? $account : null);
        });
        $events->listen(Authenticated::class, function (Authenticated $event): void {
            $id = $event->user->getAuthIdentifier();
            $user = ['id' => \is_scalar($id) ? (string) $id : ''];
            $email = $event->user instanceof \Illuminate\Database\Eloquent\Model ? $event->user->getAttribute('email') : null;
            if ($this->config('send_pii') && \is_string($email)) {
                $user['email'] = $email;
            }
            ErrorExplorer::setUser($user);
        });
        $events->listen(Logout::class, static function (): void {
            ErrorExplorer::setUser(null);
        });
        $events->listen(RouteMatched::class, function (RouteMatched $event): void {
            $this->inRequest = true;
            $name = $event->route->getName() ?? $event->route->uri();
            ErrorExplorer::setTag('route', $name);
        });
        // Le statut que l'application a décidé : une 404 servie par une page d'erreur reste une 404.
        $events->listen(RequestHandled::class, static function (RequestHandled $event): void {
            ErrorExplorer::setResponseStatus($event->response->getStatusCode());
        });
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->inJob = true;
            ErrorExplorer::setTag('job', $event->job->resolveName());
        });
        foreach ([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class] as $done) {
            $events->listen($done, function (): void {
                $this->afterJob();
            });
        }
        if ($this->config('sql_breadcrumbs')) {
            $events->listen(QueryExecuted::class, static function (QueryExecuted $query): void {
                // Le texte de la requête seulement, jamais les valeurs liées.
                ErrorExplorer::addBreadcrumb(['type' => 'query', 'category' => 'sql', 'message' => $query->sql, 'data' => ['ms' => round((float) $query->time, 1)]]);
            });
        }
        if ($this->config('log_breadcrumbs')) {
            $events->listen(MessageLogged::class, static function (MessageLogged $log): void {
                $level = ['emergency' => 'fatal', 'alert' => 'fatal', 'critical' => 'fatal', 'error' => 'error', 'warning' => 'warning', 'notice' => 'info', 'info' => 'info'][$log->level] ?? null;
                if (null !== $level) {
                    // Le message seulement : le contexte d'un journal contient souvent des données personnelles.
                    ErrorExplorer::addBreadcrumb(['type' => 'log', 'category' => 'log', 'message' => $log->message, 'level' => $level]);
                }
            });
        }
    }

    /**
     * Branché sur le rapport d'exceptions de Laravel : dontReport, les exceptions HTTP et la validation sont respectés,
     * comme pour les journaux.
     */
    private function reportExceptions(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        if (!method_exists($handler, 'reportable')) {
            return;
        }
        $handler->reportable(function (\Throwable $e): void {
            $mechanism = $this->inJob ? 'queue' : ($this->inRequest || !$this->app->runningInConsole() ? 'http' : 'console');
            ErrorExplorer::client()?->captureException($e, $mechanism, false);
        });
    }

    /** Dans un worker, chaque tâche repart d'un contexte vide, et ce qu'elle a produit part aussitôt. */
    private function afterJob(): void
    {
        $this->inJob = false;
        $client = ErrorExplorer::client();
        if (null !== $client) {
            $client->flush();
            $client->scope()->clear();
        }
    }

    private function enabled(): bool
    {
        return (bool) $this->config('enabled');
    }

    private function config(string $name): mixed
    {
        return $this->repository()->get('error-explorer.'.$name);
    }

    private function text(string $name): string
    {
        $value = $this->config($name);

        return \is_scalar($value) ? (string) $value : '';
    }

    private function repository(): Repository
    {
        $config = $this->app->make('config');
        if (!$config instanceof Repository) {
            throw new \LogicException('Configuration de Laravel introuvable');
        }

        return $config;
    }

    /** @return array<string, mixed> */
    private function sdkOptions(): array
    {
        $appEnv = $this->repository()->get('app.env');
        $appEnv = \is_string($appEnv) ? $appEnv : 'production';
        $environment = $this->config('environment');
        $proxies = $this->config('trusted_proxies');
        $options = [
            'key' => $this->text('key'),
            'secret' => $this->text('secret'),
            'environment' => \is_string($environment) && '' !== $environment ? $environment : (['prod' => 'production', 'local' => 'development'][$appEnv] ?? $appEnv),
            'trusted_proxies' => \is_array($proxies) ? $proxies : array_values(array_filter(array_map('trim', explode(',', $this->text('trusted_proxies'))))),
            'forwarded_header' => 'forwarded' === $this->config('forwarded_header') ? 'forwarded' : 'x-forwarded-for',
            'send_pii' => (bool) $this->config('send_pii'),
            'project_root' => $this->app->basePath(),
            'in_app_exclude' => ['vendor', 'storage', 'bootstrap/cache'],
            'storage_dir' => $this->app->storagePath('framework/error-explorer'),
            'sdk_name' => 'error-explorer/laravel',
            'sdk_version' => self::VERSION,
        ];
        foreach (['endpoint', 'release', 'commit', 'public_key'] as $name) {
            $value = $this->config($name);
            if (\is_string($value) && '' !== $value) {
                $options[$name] = $value;
            }
        }

        return $options;
    }
}
