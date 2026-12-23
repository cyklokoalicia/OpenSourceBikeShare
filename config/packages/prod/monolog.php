<?php

declare(strict_types=1);

use Symfony\Config\MonologConfig;

return static function (MonologConfig $monolog): void {
    $monolog->handler('BikeShare')
        ->appName('BikeShare')
        ->type('rotating_file')
        ->path('%kernel.project_dir%/var/log/log.log')
        ->maxFiles(30)
        ->level('notice');
    $monolog->handler('sentry')
        ->type('sentry')
        ->level('notice')
        ->fillExtraContext(true)
        // The bundle's hub: a client of its own (dsn) would skip before_send and send reset tokens.
        ->hubId(\Sentry\State\HubInterface::class);
};
