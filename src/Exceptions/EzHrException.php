<?php

namespace EzHr\Laravel\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Base of everything the SDK throws. Errors from EZ HR carry the HTTP status, the error code
 * (for example "validation_failed"), the field messages and the request id to quote to support.
 */
class EzHrException extends RuntimeException
{
    /**
     * @param  array<string, string>  $fields
     */
    public function __construct(
        string $message = '',
        protected int $status = 0,
        protected string $errorCode = '',
        protected array $fields = [],
        protected string $requestId = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function status(): int
    {
        return $this->status;
    }

    /** EZ HR's machine-readable error code, for example "not_found" or "sdk_ip_not_allowed". */
    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /** Alias of errorCode(). */
    public function code(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, string> field name => message
     */
    public function fields(): array
    {
        return $this->fields;
    }

    public function requestId(): string
    {
        return $this->requestId;
    }
}
