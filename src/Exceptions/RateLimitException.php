<?php

namespace EzHr\Laravel\Exceptions;

use Throwable;

/** 429: too many requests. retryAfter() is the number of seconds EZ HR asked to wait. */
class RateLimitException extends EzHrException
{
    /**
     * @param  array<string, string>  $fields
     */
    public function __construct(string $message = '', int $status = 429, string $errorCode = '', array $fields = [], string $requestId = '', protected int $retryAfter = 60, ?Throwable $previous = null)
    {
        parent::__construct($message, $status, $errorCode, $fields, $requestId, $previous);
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
