<?php

namespace EzHr\Laravel\Tests\Unit;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Facades\EzHr;
use EzHr\Laravel\Partner\Contexts;
use EzHr\Laravel\Partner\InvalidWebhookException;
use EzHr\Laravel\Partner\Webhooks;
use EzHr\Laravel\Support\Settings;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

class WebhooksTest extends TestCase
{
    private const SECRET = 'whsec_test';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('ezhr.webhook_secret', self::SECRET);
    }

    /** @return array{string, array<string, string>} */
    private function delivery(array $event = [], ?int $at = null): array
    {
        return Webhooks::sign($event + ['id' => 'ev-1', 'type' => 'notification.created', 'tenant' => ['externalId' => 'T-1'], 'data' => ['userExternalId' => 'u-9', 'title' => 'Leave request']], self::SECRET, $at);
    }

    public function test_a_fixed_vector_from_the_backend_documentation_verifies(): void
    {
        // HMAC-SHA256 of "1700000000." + body with the secret "whsec_abc": the rule EZ HR documents and signs by, computed independently
        $body = '{"id":"ev-1","type":"ping","createdAt":"2026-11-28T10:00:00Z","data":{}}';
        $headers = ['X-EzHr-Timestamp' => '1700000000', 'X-EzHr-Signature' => 'v1=15ce69c3eb09e9bdf4b244f8c6db5776e43acd9ce06fb6333efb215f81a8ee53'];
        $event = EzHr::webhooks()->verify($body, $headers, 'whsec_abc', 300, 1700000100);
        $this->assertSame('ping', $event->type);

        $this->expectException(InvalidWebhookException::class);
        EzHr::webhooks()->verify($body.'x', $headers, 'whsec_abc', 300, 1700000100);
    }

    public function test_a_genuine_delivery_is_read_from_a_request_and_from_raw_parts(): void
    {
        [$body, $headers] = $this->delivery();
        $request = Request::create('/hooks/ezhr', 'POST', [], [], [], $this->server($headers), $body);
        $event = EzHr::webhooks()->verify($request);

        $this->assertSame('ev-1', $event->id);
        $this->assertSame('notification.created', $event->type);
        $this->assertSame('T-1', $event->tenantExternalId());
        $this->assertSame('u-9', $event->userExternalId());
        $this->assertSame('Leave request', $event->data['title']);

        $again = EzHr::webhooks()->verify($body, $headers);
        $this->assertSame($event->id, $again->id);
        $this->assertSame('ev-1', EzHr::webhooks()->verify($body, array_change_key_case($headers, CASE_LOWER))->id, 'header names are not case sensitive');
    }

    /** @param array<string, string> $headers @return array<string, string> */
    private function server(array $headers): array
    {
        $out = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $k => $v) {
            $out['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $out;
    }

    public function test_a_changed_body_a_wrong_secret_and_a_missing_signature_are_refused(): void
    {
        [$body, $headers] = $this->delivery();
        foreach ([
            'changed body' => [$body.' ', $headers],
            'changed signature' => [$body, ['X-EzHr-Signature' => 'v1='.str_repeat('0', 64)] + $headers],
            'no signature' => [$body, ['X-EzHr-Timestamp' => $headers['X-EzHr-Timestamp']]],
            'no timestamp' => [$body, ['X-EzHr-Signature' => $headers['X-EzHr-Signature']]],
            'no headers' => [$body, []],
        ] as $name => [$b, $h]) {
            try {
                EzHr::webhooks()->verify($b, $h);
                $this->fail("{$name} must be refused");
            } catch (InvalidWebhookException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidWebhookException::class);
        EzHr::webhooks()->verify($body, $headers, 'whsec_someone_else');
    }

    public function test_an_old_delivery_is_a_replay_and_a_small_clock_difference_is_fine(): void
    {
        [$body, $headers] = $this->delivery([], time() - 120);
        $this->assertSame('ev-1', EzHr::webhooks()->verify($body, $headers)->id);

        [$old, $oldHeaders] = $this->delivery([], time() - 600);
        $this->expectException(InvalidWebhookException::class);
        EzHr::webhooks()->verify($old, $oldHeaders);
    }

    public function test_a_body_that_is_not_an_event_is_refused_even_when_signed(): void
    {
        $ts = (string) time();
        $body = '["not","an","event"]';
        $headers = ['X-EzHr-Timestamp' => $ts, 'X-EzHr-Signature' => 'v1='.hash_hmac('sha256', $ts.'.'.$body, self::SECRET)];
        $this->expectException(InvalidWebhookException::class);
        EzHr::webhooks()->verify($body, $headers);
    }

    public function test_a_missing_secret_names_the_env_var(): void
    {
        config(['ezhr.webhook_secret' => null]);
        $this->app->forgetInstance(Settings::class);
        $this->app->forgetInstance(Contexts::class);
        $this->app->forgetInstance(\EzHr\Laravel\EzHr::class);
        Facade::clearResolvedInstance(\EzHr\Laravel\EzHr::class);
        [$body, $headers] = $this->delivery();
        try {
            EzHr::webhooks()->verify($body, $headers);
            $this->fail('expected an exception');
        } catch (EzHrException $e) {
            $this->assertNotInstanceOf(InvalidWebhookException::class, $e, 'a missing setting is a setup problem, not a bad delivery');
            $this->assertStringContainsString('EZHR_WEBHOOK_SECRET', $e->getMessage());
        }
    }
}
