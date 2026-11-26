<?php

namespace EzHr\Laravel\Http;

use Illuminate\Support\Str;

/**
 * Per-call options. Example: $ezhr->attendance()->setRecord($cid, $body, RequestOptions::idempotencyKey('payroll-2026-11')).
 */
final class RequestOptions
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly ?string $idempotencyKey = null,
        public readonly ?string $ifMatch = null,
        public readonly ?int $timeout = null,
        public readonly array $headers = [],
    ) {}

    /** A key makes a POST safe to repeat: the SDK may retry it, and EZ HR does it once. Without an argument one is generated. */
    public static function idempotencyKey(?string $key = null): self
    {
        return new self(idempotencyKey: $key ?? (string) Str::uuid());
    }

    /** Send If-Match with an ETag from an earlier response (see Connector::lastResponse()). */
    public static function ifMatch(string $etag): self
    {
        return new self(ifMatch: $etag);
    }

    public function withTimeout(int $seconds): self
    {
        return new self($this->idempotencyKey, $this->ifMatch, $seconds, $this->headers);
    }
}
