<?php

namespace EzHr\Laravel\Support;

use EzHr\Laravel\Exceptions\EzHrException;

/**
 * The package configuration, checked when it is first used so a missing value names its env var.
 */
final class Settings
{
    public function __construct(
        public readonly ?string $baseUrl,
        public readonly ?string $clientKey,
        public readonly ?string $secretKey,
        public readonly ?string $appHost,
        public readonly int $timeout = 30,
        public readonly int $connectTimeout = 10,
        public readonly int $retries = 2,
        public readonly ?string $cacheStore = null,
        public readonly string $cachePrefix = 'ezhr',
        public readonly ?string $userAgentSuffix = null,
        public readonly ?string $partnerKey = null,
        public readonly ?string $partnerSecret = null,
        public readonly ?string $webhookSecret = null,
    ) {}

    /**
     * @param  array<string, mixed>  $c
     */
    public static function fromConfig(array $c, ?string $appUrl = null): self
    {
        $host = self::str($c['app_host'] ?? null) ?? ($appUrl !== null ? (parse_url($appUrl, PHP_URL_HOST) ?: null) : null);

        return new self(
            baseUrl: ($u = self::str($c['base_url'] ?? null)) !== null ? rtrim($u, '/') : null,
            clientKey: self::str($c['client_key'] ?? null),
            secretKey: self::str($c['secret_key'] ?? null),
            appHost: $host,
            timeout: max(1, (int) ($c['timeout'] ?? 30)),
            connectTimeout: max(1, (int) ($c['connect_timeout'] ?? 10)),
            retries: max(0, (int) ($c['retries'] ?? 2)),
            cacheStore: self::str($c['cache_store'] ?? null),
            cachePrefix: self::str($c['cache_prefix'] ?? null) ?? 'ezhr',
            userAgentSuffix: self::str($c['user_agent_suffix'] ?? null),
            partnerKey: self::str($c['partner_key'] ?? null),
            partnerSecret: self::str($c['partner_secret'] ?? null),
            webhookSecret: self::str($c['webhook_secret'] ?? null),
        );
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    /** @throws EzHrException when something the SDK cannot work without is missing */
    public function validated(): self
    {
        foreach ([
            'EZHR_BASE_URL' => $this->baseUrl,
            'EZHR_CLIENT_KEY' => $this->clientKey,
            'EZHR_SECRET_KEY' => $this->secretKey,
        ] as $env => $value) {
            if ($value === null) {
                throw new EzHrException("EZ HR is not configured: set {$env} in your .env file (see config/ezhr.php).");
            }
        }
        if ($this->appHost === null) {
            throw new EzHrException('EZ HR is not configured: the app host is unknown. Set APP_URL, or EZHR_APP_HOST in your .env file.');
        }

        return $this;
    }

    /** @throws EzHrException when a partner cannot work without something */
    public function validatedPartner(): self
    {
        foreach ([
            'EZHR_BASE_URL' => $this->baseUrl,
            'EZHR_PARTNER_KEY' => $this->partnerKey,
            'EZHR_PARTNER_SECRET' => $this->partnerSecret,
        ] as $env => $value) {
            if ($value === null) {
                throw new EzHrException("EZ HR is not configured for a partner: set {$env} in your .env file (see config/ezhr.php).");
            }
        }

        return $this;
    }
}
