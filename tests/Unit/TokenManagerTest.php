<?php

namespace EzHr\Laravel\Tests\Unit;

use EzHr\Laravel\Auth\TokenManager;
use EzHr\Laravel\Exceptions\AuthenticationException;
use EzHr\Laravel\Exceptions\ConnectionException;
use EzHr\Laravel\Exceptions\ForbiddenException;
use EzHr\Laravel\Exceptions\RateLimitException;
use EzHr\Laravel\Exceptions\SdkDisabledException;
use EzHr\Laravel\Support\Settings;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class TokenManagerTest extends TestCase
{
    public function test_it_fetches_once_and_caches(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token())]);
        $m = $this->app->make(TokenManager::class);
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('tok-1', $m->token());
        }
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://ezhr.test/v1/sdk/token'
            && $r->method() === 'POST'
            && $r->data() === ['clientKey' => 'ezk_client', 'secretKey' => 'ezs_secret']
            && $r->header('X-EzHr-App-Host') === ['app.example.com']);
    }

    public function test_it_renews_before_the_token_expires(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::sequence()->push($this->token('tok-1'))->push($this->token('tok-2'))]);
        $m = $this->app->make(TokenManager::class);
        $this->assertSame('tok-1', $m->token());
        Carbon::setTestNow(now()->addSeconds(841)); // 900 s token, kept for 840 s
        $this->assertSame('tok-2', $m->token());
        Carbon::setTestNow();
    }

    public function test_forget_makes_the_next_call_fetch_again(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::sequence()->push($this->token('tok-1'))->push($this->token('tok-2'))]);
        $m = $this->app->make(TokenManager::class);
        $m->token();
        $m->forget();
        $this->assertSame('tok-2', $m->token());
    }

    public function test_the_tokens_of_two_keys_do_not_mix(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::sequence()->push($this->token('tok-a'))->push($this->token('tok-b'))]);
        $this->assertSame('tok-a', $this->app->make(TokenManager::class)->token());
        config(['ezhr.client_key' => 'ezk_other']);
        $this->app->forgetInstance(Settings::class);
        $this->app->forgetInstance(TokenManager::class);
        $this->assertSame('tok-b', $this->app->make(TokenManager::class)->token());
    }

    public function test_a_bad_key_says_to_check_the_env_file(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->error('invalid_client', 'The client key or secret key is not valid.'), 401)]);
        try {
            $this->app->make(TokenManager::class)->token();
            $this->fail('expected AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertStringContainsString('EZHR_CLIENT_KEY', $e->getMessage());
            $this->assertSame('invalid_client', $e->errorCode());
            $this->assertSame('req-1', $e->requestId());
        }
    }

    public function test_sdk_disabled_and_other_refusals_have_their_own_exceptions(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::sequence()
            ->push($this->error('sdk_disabled'), 403)
            ->push($this->error('sdk_ip_not_allowed'), 403)
            ->push($this->error('too_many_attempts'), 429, ['Retry-After' => '900'])]);
        $m = $this->app->make(TokenManager::class);
        $this->expectThrown(fn () => $m->token(), SdkDisabledException::class);
        $this->expectThrown(fn () => $m->token(), ForbiddenException::class);
        try {
            $m->token();
        } catch (RateLimitException $e) {
            $this->assertSame(900, $e->retryAfter());
        }
    }

    public function test_an_unreachable_server_is_a_connection_exception(): void
    {
        Http::fake(['ezhr.test/*' => fn () => throw new HttpConnectionException('timeout')]);
        $this->expectThrown(fn () => $this->app->make(TokenManager::class)->token(), ConnectionException::class);
    }

    private function expectThrown(callable $fn, string $class): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);

            return;
        }
        $this->fail("expected {$class}");
    }
}
