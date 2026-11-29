<?php

namespace EzHr\Laravel;

use EzHr\Laravel\Auth\TokenManager;
use EzHr\Laravel\Console\InstallCommand;
use EzHr\Laravel\Console\TestConnectionCommand;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Partner\Contexts;
use EzHr\Laravel\Support\FileUploader;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\ServiceProvider;

class EzHrServiceProvider extends ServiceProvider
{
    public const VERSION = '1.2.0';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ezhr.php', 'ezhr');

        $this->app->singleton(Settings::class, function ($app): Settings {
            /** @var array<string, mixed> $config */
            $config = $app['config']->get('ezhr', []);

            return Settings::fromConfig($config, (string) $app['config']->get('app.url'));
        });
        $this->app->singleton(TokenManager::class, fn ($app) => new TokenManager($app->make(Http::class), $app->make(CacheFactory::class), $app->make(Settings::class), self::VERSION));
        $this->app->singleton(Connector::class, fn ($app) => new Connector(
            $app->make(Http::class), $app->make(Settings::class), $app->make(TokenManager::class), $app->make(Dispatcher::class),
        ));
        $this->app->singleton(FileUploader::class, fn ($app) => new FileUploader($app->make(Connector::class), $app->make(Http::class), $app->make(Settings::class)));
        $this->app->singleton(Contexts::class, fn ($app) => new Contexts($app->make(Http::class), $app->make(CacheFactory::class), $app->make(Settings::class), $app->make(Dispatcher::class), self::VERSION, $app->bound('ezhr.sleeper') ? $app->make('ezhr.sleeper') : null));
        $this->app->singleton(EzHr::class, fn ($app) => new EzHr($app->make(Connector::class), $app->make(FileUploader::class), $app->make(Contexts::class)));
        $this->app->alias(EzHr::class, 'ezhr');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/ezhr.php' => $this->app->configPath('ezhr.php')], 'ezhr-config');
            $this->commands([InstallCommand::class, TestConnectionCommand::class]);
        }
    }
}
