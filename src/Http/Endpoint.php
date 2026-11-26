<?php

namespace EzHr\Laravel\Http;

use Attribute;

/**
 * The EZ HR operation a resource method calls, written as it appears in openapi.yaml:
 * #[Endpoint('GET /v1/companies/{cid}/employees')]. The coverage test reads these.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Endpoint
{
    public function __construct(public readonly string $route) {}

    public function method(): string
    {
        return strtoupper(explode(' ', $this->route, 2)[0]);
    }

    public function path(): string
    {
        return explode(' ', $this->route, 2)[1] ?? '';
    }
}
