<?php

namespace EzHr\Laravel\Testing;

use Closure;
use EzHr\Laravel\Auth\TokenManager;
use EzHr\Laravel\EzHr;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Partner\Contexts;
use EzHr\Laravel\Support\FileUploader;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;

/**
 * Test your own code without an EZ HR server. Through the facade:
 *
 *     EzHr::fake([
 *         'GET /v1/companies/{cid}/employees' => ['data' => [['id' => 'e1']]],
 *         'POST /v1/org/companies' => fn ($request) => ['id' => 'c1', 'legalName' => $request['legalName']],
 *     ]);
 *     // ... run your code ...
 *     EzHr::assertSent('POST /v1/org/companies');
 *
 * A response is an array (sent as 200 JSON), a closure that gets the request and returns an array, or an
 * Http::response(...) when you need a status or headers. A call you did not fake answers 404 "not_faked".
 */
final class EzHrFake
{
    /** @var array<int, array{string, string, mixed}> method, regex, response */
    private static array $routes = [];

    /**
     * @param  array<string, mixed>  $responses  "METHOD /path/{param}" => response
     */
    public static function install(Container $app, array $responses = []): void
    {
        self::$routes = [];
        foreach ($responses as $route => $response) {
            [$method, $path] = array_pad(explode(' ', trim($route), 2), 2, '');
            if ($path === '') {
                throw new \InvalidArgumentException("EzHr::fake() keys look like 'GET /v1/org/companies', got '{$route}'.");
            }
            self::$routes[] = [strtoupper($method), '#^'.preg_replace('#\\\{\w+\\\}#', '[^/]+', preg_quote(rtrim($path, '/'), '#')).'/?$#', $response];
        }

        // Settings the app may not have: the fake needs a base URL, a key pair and a host.
        $config = $app->make(Repository::class);
        foreach (['base_url' => 'https://ezhr.fake', 'client_key' => 'ezk_fake', 'secret_key' => 'ezs_fake', 'partner_key' => 'ezp_fake', 'partner_secret' => 'ezps_fake', 'webhook_secret' => 'whsec_fake'] as $k => $v) {
            if (! $config->get("ezhr.{$k}")) {
                $config->set("ezhr.{$k}", $v);
            }
        }
        if (! $config->get('ezhr.app_host') && ! $config->get('app.url')) {
            $config->set('ezhr.app_host', 'localhost');
        }
        foreach ([Settings::class, TokenManager::class, Connector::class, FileUploader::class, Contexts::class, EzHr::class] as $abstract) {
            $app->forgetInstance($abstract);
        }
        Facade::clearResolvedInstance(EzHr::class); // a facade that was used before would keep the old instance

        Http::fake(fn (Request $request) => self::answer($request));
    }

    private static function answer(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (self::isTokenPath($path)) {
            return Http::response(['accessToken' => 'fake-token', 'tokenType' => 'Bearer', 'expiresIn' => 900, 'organization' => ['id' => 'fake', 'name' => 'Fake Org', 'slug' => 'fake']]);
        }
        foreach (self::$routes as [$method, $regex, $response]) {
            if (($method === $request->method()) && preg_match($regex, $path)) {
                $out = $response instanceof Closure ? $response($request) : $response;

                return is_array($out) ? Http::response($out) : $out;
            }
        }

        return Http::response(['error' => ['code' => 'not_faked', 'message' => "No fake response for {$request->method()} {$path}. Add it to EzHr::fake().", 'requestId' => 'fake']], 404);
    }

    /** The token exchanges: an SDK key, a partner, and the partner's tenant and user tokens. They are not your code's requests. */
    private static function isTokenPath(string $path): bool
    {
        return $path === '/v1/sdk/token' || $path === '/v1/partner/token'
            || (bool) preg_match('#^/v1/partner/tenants/[^/]+(/users/[^/]+)?/token$#', $path);
    }

    /** @return array<int, Request> the requests your code made, without the token exchange */
    public static function sent(): array
    {
        $out = [];
        foreach (Http::recorded() as [$request]) {
            if (! self::isTokenPath((string) parse_url($request->url(), PHP_URL_PATH))) {
                $out[] = $request;
            }
        }

        return $out;
    }

    /**
     * @param  string|callable(Request): bool  $match  "METHOD /path/{param}" or a callback that gets the request
     */
    public static function assertSent(string|callable $match, ?int $times = null): void
    {
        $hits = array_filter(self::sent(), self::matcher($match));
        Assert::assertNotEmpty($hits, 'No matching request was sent to EZ HR. Sent: '.self::describe());
        if ($times !== null) {
            Assert::assertCount($times, $hits, 'Expected '.$times.' matching request(s) to EZ HR.');
        }
    }

    public static function assertNotSent(string|callable $match): void
    {
        Assert::assertEmpty(array_filter(self::sent(), self::matcher($match)), 'A matching request was sent to EZ HR.');
    }

    public static function assertNothingSent(): void
    {
        Assert::assertSame([], self::sent(), 'Requests were sent to EZ HR: '.self::describe());
    }

    public static function assertSentCount(int $count): void
    {
        Assert::assertCount($count, self::sent(), 'Sent: '.self::describe());
    }

    /**
     * @param  string|callable(Request): bool  $match
     */
    private static function matcher(string|callable $match): callable
    {
        if (is_callable($match)) {
            return $match;
        }
        [$method, $path] = array_pad(explode(' ', trim($match), 2), 2, '');
        $regex = '#^'.preg_replace('#\\\{\w+\\\}#', '[^/]+', preg_quote(rtrim($path, '/'), '#')).'/?$#';

        return fn (Request $r): bool => strtoupper($method) === $r->method() && (bool) preg_match($regex, (string) parse_url($r->url(), PHP_URL_PATH));
    }

    private static function describe(): string
    {
        $list = array_map(fn (Request $r) => $r->method().' '.parse_url($r->url(), PHP_URL_PATH), self::sent());

        return $list === [] ? 'nothing' : implode(', ', $list);
    }
}
