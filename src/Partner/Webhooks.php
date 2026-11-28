<?php

namespace EzHr\Laravel\Partner;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Support\Settings;
use Illuminate\Http\Request;

/**
 * Checks that a webhook really came from EZ HR. EZ HR signs every delivery with `X-EzHr-Signature: v1=<hex>`, the HMAC-SHA256
 * of "<X-EzHr-Timestamp>.<raw body>" with your signing secret, and a delivery older than five minutes is refused so that a
 * captured one cannot be replayed.
 *
 *     $event = EzHr::webhooks()->verify($request);   // throws InvalidWebhookException when it is not genuine
 */
class Webhooks
{
    public function __construct(private readonly Settings $settings) {}

    /**
     * @param  Request|string  $request  the Laravel request, or the raw body (then pass $headers)
     * @param  array<string, string|array<int, string>>  $headers
     *
     * @throws InvalidWebhookException
     */
    public function verify(Request|string $request, array $headers = [], ?string $secret = null, int $tolerance = 300, ?int $now = null): WebhookEvent
    {
        $secret ??= $this->settings->webhookSecret;
        if ($secret === null || $secret === '') {
            throw new EzHrException('The webhook signing secret is not set: put EZHR_WEBHOOK_SECRET in your .env file.');
        }
        if ($request instanceof Request) {
            $body = $request->getContent();
            $get = fn (string $h): string => (string) $request->header($h, '');
        } else {
            $body = $request;
            $lower = array_change_key_case($headers, CASE_LOWER);
            $get = function (string $h) use ($lower): string {
                $v = $lower[strtolower($h)] ?? '';

                return is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
            };
        }

        $timestamp = $get('X-EzHr-Timestamp');
        $signature = $get('X-EzHr-Signature');
        if ($timestamp === '' || $signature === '' || ! ctype_digit($timestamp)) {
            throw new InvalidWebhookException('The request carries no EZ HR signature.');
        }
        if (abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            throw new InvalidWebhookException('The delivery is too old (or the clock is wrong): it may be a replay.');
        }
        $expected = 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        if (! hash_equals($expected, $signature)) {
            throw new InvalidWebhookException('The signature does not match: the body was changed, or the signing secret is not the one EZ HR used.');
        }

        $json = json_decode($body, true);
        if (! is_array($json) || ! is_string($json['id'] ?? null) || ! is_string($json['type'] ?? null)) {
            throw new InvalidWebhookException('The body is not an EZ HR event.');
        }

        return new WebhookEvent(
            $json['id'], $json['type'], (string) ($json['createdAt'] ?? ''),
            is_array($json['tenant'] ?? null) ? $json['tenant'] : null,
            is_array($json['data'] ?? null) ? $json['data'] : [],
        );
    }

    /**
     * A signed delivery for your own tests: [$body, $headers] to post to your webhook route.
     *
     * @param  array<string, mixed>  $event  {id?, type, createdAt?, tenant?, data?}
     * @return array{string, array<string, string>}
     */
    public static function sign(array $event, string $secret, ?int $now = null): array
    {
        $event += ['id' => bin2hex(random_bytes(8)), 'createdAt' => gmdate('c'), 'data' => []];
        $body = (string) json_encode($event);
        $ts = (string) ($now ?? time());

        return [$body, ['X-EzHr-Event' => (string) ($event['type'] ?? ''), 'X-EzHr-Delivery' => (string) $event['id'], 'X-EzHr-Timestamp' => $ts, 'X-EzHr-Signature' => 'v1='.hash_hmac('sha256', $ts.'.'.$body, $secret)]];
    }
}
