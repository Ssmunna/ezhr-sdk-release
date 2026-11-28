<?php

namespace EzHr\Laravel\Auth;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Application;

/**
 * A token that lives in the cache for a little less than it is valid. A cache lock makes only one of many queue workers
 * fetch a new one. Partner, tenant and user tokens are all kept this way.
 */
abstract class CachedTokenSource implements TokenSource
{
    public function __construct(
        protected readonly CacheFactory $cache,
        protected readonly Settings $settings,
        protected readonly string $version = '1',
    ) {}

    /** The part of the cache key that tells this token from the others. */
    abstract protected function cacheName(): string;

    /**
     * @return array{string, int} the token and how many seconds it is valid
     */
    abstract protected function fetch(): array;

    public function validated(): Settings
    {
        return $this->settings->validatedPartner();
    }

    public function token(): string
    {
        $this->validated();
        $store = $this->store();
        $key = $this->settings->cachePrefix.':'.$this->cacheName();
        $cached = $store->get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $get = function () use ($store, $key): string {
            $again = $store->get($key); // another worker may have fetched it while we waited for the lock
            if (is_string($again) && $again !== '') {
                return $again;
            }
            [$token, $ttl] = $this->fetch();
            if ($token === '') {
                throw new EzHrException('EZ HR answered the token request without a token.');
            }
            $store->put($key, $token, max(1, ($ttl > 0 ? $ttl : 900) - 60));

            return $token;
        };

        $inner = $store->getStore();
        if ($inner instanceof LockProvider) {
            /** @var string */
            return $inner->lock($this->settings->cachePrefix.':lock:'.$this->cacheName(), 15)->block(15, $get);
        }

        return $get();
    }

    public function forget(): void
    {
        $this->store()->forget($this->settings->cachePrefix.':'.$this->cacheName());
    }

    protected function store(): Repository
    {
        return $this->cache->store($this->settings->cacheStore);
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
