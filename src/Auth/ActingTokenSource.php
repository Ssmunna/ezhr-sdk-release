<?php

namespace EzHr\Laravel\Auth;

use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

/**
 * The token of a tenant (system work, as the tenant's Owner) or of one person of a tenant, asked from EZ HR with the
 * partner token. The cache key names the tenant and the person, so two tenants never share a token.
 */
class ActingTokenSource extends CachedTokenSource
{
    public function __construct(
        private readonly Connector $partner,
        CacheFactory $cache,
        Settings $settings,
        private readonly string $tenant,
        private readonly ?string $user = null,
        string $version = '1',
    ) {
        parent::__construct($cache, $settings, $version);
    }

    protected function cacheName(): string
    {
        $base = ($this->user === null ? 'tenant:' : 'user:').sha1((string) $this->settings->partnerKey).':'.rawurlencode($this->tenant);

        return $this->user === null ? $base : $base.':'.rawurlencode($this->user);
    }

    protected function fetch(): array
    {
        $path = '/v1/partner/tenants/'.rawurlencode($this->tenant).($this->user === null ? '' : '/users/'.rawurlencode($this->user)).'/token';
        $answer = $this->partner->request('POST', $path, [], []);

        return is_array($answer) ? [(string) ($answer['accessToken'] ?? ''), (int) ($answer['expiresIn'] ?? 0)] : ['', 0];
    }
}
