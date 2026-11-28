<?php

namespace EzHr\Laravel\Auth;

use EzHr\Laravel\Exceptions\AuthenticationException;
use EzHr\Laravel\Exceptions\ConnectionException;
use EzHr\Laravel\Support\ErrorMapper;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Factory as Http;

/** Swaps the partner key and secret for a 15 minute partner token. */
class PartnerTokenManager extends CachedTokenSource
{
    public function __construct(private readonly Http $http, CacheFactory $cache, Settings $settings, string $version = '1')
    {
        parent::__construct($cache, $settings, $version);
    }

    protected function cacheName(): string
    {
        return 'partner:'.sha1((string) $this->settings->partnerKey);
    }

    protected function fetch(): array
    {
        $s = $this->settings;
        try {
            $response = $this->http->baseUrl((string) $s->baseUrl)
                ->acceptJson()
                ->withHeaders(['User-Agent' => $this->userAgent()])
                ->timeout($s->timeout)->connectTimeout($s->connectTimeout)
                ->post('/v1/partner/token', ['partnerKey' => $s->partnerKey, 'secretKey' => $s->partnerSecret]);
        } catch (HttpConnectionException $e) {
            throw new ConnectionException('Could not reach EZ HR at '.$s->baseUrl.': '.$e->getMessage(), 0, '', [], '', $e);
        }

        if ($response->failed()) {
            $e = ErrorMapper::fromResponse($response);
            if ($e instanceof AuthenticationException) {
                throw new AuthenticationException('EZ HR did not accept the partner key and secret. Check EZHR_PARTNER_KEY and EZHR_PARTNER_SECRET in your .env file (the key may have been revoked). '.$e->getMessage(), $e->status(), $e->errorCode(), [], $e->requestId());
            }
            throw $e;
        }

        return [(string) $response->json('accessToken'), (int) $response->json('expiresIn')];
    }
}
