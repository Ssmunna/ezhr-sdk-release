<?php

namespace EzHr\Laravel\Partner;

use Closure;
use EzHr\Laravel\Auth\ActingTokenSource;
use EzHr\Laravel\Auth\PartnerTokenManager;
use EzHr\Laravel\EzHr;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Support\FileUploader;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory as Http;

/**
 * Builds the clients a partner works through: the partner itself, one of its tenants, and one person of a tenant.
 * Each has its own token source and cache key, and they share the HTTP layer, so a hundred queue workers still make
 * one token request per tenant and per person every 15 minutes.
 */
class Contexts
{
    private ?Connector $partnerConnector = null;

    private ?FileUploader $partnerUploader = null;

    /** @var array<string, EzHr> */
    private array $clients = [];

    /**
     * @param  ?Closure(int): void  $sleeper
     */
    public function __construct(
        private readonly Http $http,
        private readonly CacheFactory $cache,
        private readonly Settings $settings,
        private readonly ?Dispatcher $events = null,
        private readonly string $version = '1',
        private readonly ?Closure $sleeper = null,
    ) {}

    /** The HTTP layer signed in as the partner itself (tenants, users, the webhook). */
    public function partnerConnector(): Connector
    {
        return $this->partnerConnector ??= new Connector($this->http, $this->settings, new PartnerTokenManager($this->http, $this->cache, $this->settings, $this->version), $this->events, $this->sleeper);
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function partnerUploader(): FileUploader
    {
        return $this->partnerUploader ??= new FileUploader($this->partnerConnector(), $this->http, $this->settings);
    }

    /** The tenant as its Owner: the whole organization API, for system work. No /me. */
    public function tenant(string $tenant): EzHr
    {
        return $this->clients['t:'.$tenant] ??= $this->make(new ActingTokenSource($this->partnerConnector(), $this->cache, $this->settings, $tenant, null, $this->version), $tenant, null);
    }

    /** One person of a tenant: their own roles and scope, and /me. */
    public function user(string $tenant, string $user): EzHr
    {
        return $this->clients['u:'.$tenant.':'.$user] ??= $this->make(new ActingTokenSource($this->partnerConnector(), $this->cache, $this->settings, $tenant, $user, $this->version), $tenant, $user);
    }

    private function make(ActingTokenSource $tokens, string $tenant, ?string $user): EzHr
    {
        $connector = new Connector($this->http, $this->settings, $tokens, $this->events, $this->sleeper);

        return new EzHr($connector, new FileUploader($connector, $this->http, $this->settings), $this, $tenant, $user);
    }
}
