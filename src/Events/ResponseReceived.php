<?php

namespace EzHr\Laravel\Events;

/** Fired after each answer from EZ HR. Never carries a body or the token. */
final class ResponseReceived
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly int $status,
        public readonly int $milliseconds,
        public readonly string $requestId,
    ) {}
}
