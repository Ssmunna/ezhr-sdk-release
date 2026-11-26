<?php

namespace EzHr\Laravel\Support;

use EzHr\Laravel\Exceptions\AuthenticationException;
use EzHr\Laravel\Exceptions\ConflictException;
use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Exceptions\ForbiddenException;
use EzHr\Laravel\Exceptions\NotFoundException;
use EzHr\Laravel\Exceptions\RateLimitException;
use EzHr\Laravel\Exceptions\SdkDisabledException;
use EzHr\Laravel\Exceptions\ServerException;
use EzHr\Laravel\Exceptions\ValidationException;
use Illuminate\Http\Client\Response;

/**
 * Turns EZ HR's error envelope, {"error": {"code", "message", "fields", "requestId"}}, into an exception.
 */
final class ErrorMapper
{
    public static function fromResponse(Response $response): EzHrException
    {
        $status = $response->status();
        $json = $response->json();
        $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = is_string($error['code'] ?? null) ? $error['code'] : '';
        $message = is_string($error['message'] ?? null) && $error['message'] !== '' ? $error['message'] : "EZ HR answered with HTTP {$status}.";
        $requestId = (is_string($error['requestId'] ?? null) ? $error['requestId'] : '') ?: $response->header('X-Request-Id');
        $fields = [];
        if (is_array($error['fields'] ?? null)) {
            foreach ($error['fields'] as $k => $v) {
                $fields[(string) $k] = is_scalar($v) ? (string) $v : '';
            }
        }

        if ($status === 422 && $fields !== []) {
            // the generic "Check the highlighted fields." says nothing in a log: add which fields and why
            $message .= ' ('.implode('; ', array_map(fn ($k, $v) => $k.': '.$v, array_keys($fields), $fields)).')';
        }

        return match (true) {
            $status === 401 => new AuthenticationException($message, $status, $code, $fields, $requestId),
            $status === 403 && $code === 'sdk_disabled' => new SdkDisabledException($message, $status, $code, $fields, $requestId),
            $status === 403 => new ForbiddenException($message, $status, $code, $fields, $requestId),
            $status === 404 => new NotFoundException($message, $status, $code, $fields, $requestId),
            $status === 409, $status === 412 => new ConflictException($message, $status, $code, $fields, $requestId),
            $status === 422 => new ValidationException($message, $status, $code, $fields, $requestId),
            $status === 429 => new RateLimitException($message, $status, $code, $fields, $requestId, self::retryAfter($response) ?? 60),
            $status >= 500 => new ServerException($message, $status, $code, $fields, $requestId),
            default => new EzHrException($message, $status, $code, $fields, $requestId),
        };
    }

    /** Seconds from a Retry-After header, or null. */
    public static function retryAfter(Response $response): ?int
    {
        $h = $response->header('Retry-After');

        return $h !== '' && ctype_digit($h) ? (int) $h : null;
    }
}
