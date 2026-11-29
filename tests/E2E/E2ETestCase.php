<?php

namespace EzHr\Laravel\Tests\E2E;

use EzHr\Laravel\Auth\TokenManager;
use EzHr\Laravel\EzHr;
use EzHr\Laravel\EzHrServiceProvider;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Partner\Contexts;
use EzHr\Laravel\Support\FileUploader;
use EzHr\Laravel\Support\Settings;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Real HTTP against a running EZ HR backend. Prepared by sdk/scripts/e2e.sh, which sets the EZHR_E2E_* variables.
 * Without them every test is skipped, so a plain `phpunit` run never needs a backend.
 */
abstract class E2ETestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [EzHrServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('ezhr.base_url', getenv('EZHR_BASE_URL') ?: null);
        $app['config']->set('ezhr.client_key', getenv('EZHR_CLIENT_KEY') ?: null);
        $app['config']->set('ezhr.secret_key', getenv('EZHR_SECRET_KEY') ?: null);
        $app['config']->set('ezhr.app_host', getenv('EZHR_APP_HOST') ?: 'e2e.test');
        $app['config']->set('ezhr.partner_key', getenv('EZHR_PARTNER_KEY') ?: null);
        $app['config']->set('ezhr.partner_secret', getenv('EZHR_PARTNER_SECRET') ?: null);
        $app['config']->set('ezhr.retries', 0);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('EZHR_E2E') !== '1') {
            $this->markTestSkipped('End-to-end tests need a backend: run sdk/scripts/e2e.sh.');
        }
    }

    /** Use another key pair for the SDK from here on (the cached token and the connection are rebuilt). */
    protected function useKey(string $client, string $secret): void
    {
        config(['ezhr.client_key' => $client, 'ezhr.secret_key' => $secret]);
        foreach ([Settings::class, TokenManager::class, Connector::class, FileUploader::class, Contexts::class, EzHr::class] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        Facade::clearResolvedInstance(EzHr::class); // the facade keeps the old instance
        $this->app['cache']->store()->flush();
    }

    protected function env(string $name): string
    {
        return (string) getenv($name);
    }

    /**
     * A call to the organization's own API as the person who owns it (not through the SDK): used to manage keys.
     *
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    protected function ownerCall(string $method, string $path, array $body = []): array
    {
        static $token = null;
        $base = $this->env('EZHR_BASE_URL');
        if ($token === null) {
            $login = Http::baseUrl($base)->post('/v1/auth/login', ['companyCode' => $this->env('EZHR_E2E_SLUG'), 'email' => $this->env('EZHR_E2E_OWNER_EMAIL'), 'password' => $this->env('EZHR_E2E_OWNER_PASSWORD')]);
            $token = (string) $login->json('accessToken');
            $this->assertNotSame('', $token, 'the owner could not sign in: '.$login->body());
        }
        $r = Http::baseUrl($base)->withToken($token)->withBody($body === [] ? '{}' : (string) json_encode($body), 'application/json')->send($method, $path);
        $this->assertLessThan(300, $r->status(), "{$method} {$path}: ".$r->body());

        return $r->json() ?? [];
    }

    /** Turn the SDK on or off for the test organization, as Platform Admin does. */
    protected function sdkSwitch(string $state): void
    {
        exec($this->env('EZHR_E2E_SWITCH').' '.escapeshellarg($state).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    /** Act as another partner (or another key of the same one) from here on. */
    protected function usePartner(string $key, string $secret): void
    {
        config(['ezhr.partner_key' => $key, 'ezhr.partner_secret' => $secret]);
        foreach ([Settings::class, TokenManager::class, Connector::class, FileUploader::class, Contexts::class, EzHr::class] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        Facade::clearResolvedInstance(EzHr::class);
        $this->app['cache']->store()->flush();
    }
}
