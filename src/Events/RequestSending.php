<?php

namespace EzHr\Laravel\Events;

/** Fired before each request to EZ HR. Never carries a body or the token. */
final class RequestSending
{
    public function __construct(public readonly string $method, public readonly string $path) {}
}
