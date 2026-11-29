<?php

namespace EzHr\Laravel\Tests;

use EzHr\Laravel\Auth\TokenManager;
use EzHr\Laravel\EzHrServiceProvider;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory as Http;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /** @var array<int, int> milliseconds the Connector would have waited */
    protected array $sleeps = [];

    protected function getPackageProviders($app): array
    {
        return [EzHrServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://app.example.com');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('ezhr.base_url', 'https://ezhr.test');
        $app['config']->set('ezhr.client_key', 'ezk_client');
        $app['config']->set('ezhr.secret_key', 'ezs_secret');
        $app['config']->set('ezhr.retries', 2);
    }

    protected function setUp(): void
    {
        parent::setUp();
        // no real sleeping in tests: record what the Connector would wait
        $this->app->instance('ezhr.sleeper', function (int $ms): void {
            $this->sleeps[] = $ms;
        });
        $this->app->singleton(Connector::class, fn ($app) => new Connector(
            $app->make(Http::class), $app->make(Settings::class), $app->make(TokenManager::class), $app->make(Dispatcher::class),
            function (int $ms): void {
                $this->sleeps[] = $ms;
            },
        ));
    }

    protected function cache(): Repository
    {
        return $this->app->make(CacheFactory::class)->store();
    }

    /** @return array<string, mixed> */
    protected function token(string $token = 'tok-1', int $expiresIn = 900): array
    {
        return ['accessToken' => $token, 'tokenType' => 'Bearer', 'expiresIn' => $expiresIn, 'organization' => ['id' => 'o1', 'name' => 'Acme', 'slug' => 'acme']];
    }

    /** @return array<string, mixed> */
    protected function error(string $code, string $message = 'Nope.', array $fields = []): array
    {
        return ['error' => array_filter(['code' => $code, 'message' => $message, 'fields' => $fields ?: null, 'requestId' => 'req-1'])];
    }
}
