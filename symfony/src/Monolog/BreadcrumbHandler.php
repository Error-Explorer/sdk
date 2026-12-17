<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony\Monolog;

use ErrorExplorer\ErrorExplorer;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Journaux dans le fil d'Ariane (Monolog 3), à partir du niveau info. Le message seulement : le contexte d'un journal
 * contient souvent des données personnelles. À déclarer dans config/packages/monolog.yaml :
 *
 *     monolog:
 *         handlers:
 *             error_explorer: { type: service, id: ErrorExplorer\Symfony\Monolog\BreadcrumbHandler }
 */
final class BreadcrumbHandler extends AbstractProcessingHandler
{
    public function __construct(int|string|Level $level = Level::Info)
    {
        parent::__construct($level, true);
    }

    protected function write(LogRecord $record): void
    {
        ErrorExplorer::addBreadcrumb([
            'type' => 'log',
            'category' => $record->channel,
            'message' => $record->message,
            'level' => match (true) {
                $record->level->value >= Level::Critical->value => 'fatal',
                $record->level->value >= Level::Error->value => 'error',
                $record->level->value >= Level::Warning->value => 'warning',
                $record->level->value >= Level::Info->value => 'info',
                default => 'debug',
            },
        ]);
    }
}
