<?php

namespace EzHr\Laravel\Auth;

use EzHr\Laravel\Exceptions\AuthenticationException;
use EzHr\Laravel\Exceptions\ConnectionException;
use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Support\ErrorMapper;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Factory as Http;

/**
 * Swaps the client key and secret key for a 15 minute token, keeps it in the cache and renews it.
 * Many queue workers share one token; a cache lock makes only one of them fetch a new one.
 */
class TokenManager implements TokenSource
{
    public function __construct(
        private readonly Http $http,
        private readonly CacheFactory $cache,
        private readonly Settings $settings,
        private readonly string $version = '1',
    ) {}

    public function validated(): Settings
    {
        return $this->settings->validated();
    }

    public function token(): string
    {
        $s = $this->settings->validated();
        $store = $this->store();
        $key = $this->cacheKey();
        $cached = $store->get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $fetch = function () use ($store, $key): string {
            $again = $store->get($key); // another worker may have fetched it while we waited for the lock
            if (is_string($again) && $again !== '') {
                return $again;
            }

            return $this->fetch($store, $key);
        };

        $inner = $store->getStore();
        if ($inner instanceof LockProvider) {
            /** @var string */
            return $inner->lock($this->settings->cachePrefix.':lock:'.sha1((string) $s->clientKey), 15)->block(15, $fetch);
        }

        return $fetch();
    }

    /** Drops the cached token, so the next call fetches a new one. */
    public function forget(): void
    {
        $this->store()->forget($this->cacheKey());
    }

    private function store(): Repository
    {
        return $this->cache->store($this->settings->cacheStore);
    }

    private function cacheKey(): string
    {
        return $this->settings->cachePrefix.':token:'.sha1((string) $this->settings->clientKey);
    }

    private function fetch(Repository $store, string $key): string
    {
        $s = $this->settings;
        try {
            $response = $this->http->baseUrl((string) $s->baseUrl)
                ->acceptJson()
                ->withHeaders(['X-EzHr-App-Host' => (string) $s->appHost, 'User-Agent' => $this->userAgent()])
                ->timeout($s->timeout)->connectTimeout($s->connectTimeout)

                ->post('/v1/sdk/token', ['clientKey' => $s->clientKey, 'secretKey' => $s->secretKey]);
        } catch (HttpConnectionException $e) {
            throw new ConnectionException('Could not reach EZ HR at '.$s->baseUrl.': '.$e->getMessage(), 0, '', [], '', $e);
        }

        if ($response->failed()) {
            $e = ErrorMapper::fromResponse($response);
            if ($e instanceof AuthenticationException) {
                throw new AuthenticationException('EZ HR did not accept the client key and secret key. Check EZHR_CLIENT_KEY and EZHR_SECRET_KEY in your .env file (they may have been regenerated or revoked). '.$e->getMessage(), $e->status(), $e->errorCode(), [], $e->requestId());
            }
            throw $e;
        }

        $token = $response->json('accessToken');
        $ttl = (int) $response->json('expiresIn');
        if (! is_string($token) || $token === '') {
            throw new EzHrException('EZ HR answered the token request without a token.', $response->status());
        }
        $store->put($key, $token, max(1, ($ttl > 0 ? $ttl : 900) - 60));

        return $token;
    }

    public function userAgent(): string
    {
        $ua = 'ezhr-laravel/'.$this->version.' php/'.PHP_VERSION;
        if (class_exists(Application::class)) {
            $ua .= ' laravel/'.Application::VERSION;
        }

        return trim($ua.' '.(string) $this->settings->userAgentSuffix);
    }
}
