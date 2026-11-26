<?php

namespace EzHr\Laravel\Tests\Unit;

use EzHr\Laravel\Events\RequestSending;
use EzHr\Laravel\Events\ResponseReceived;
use EzHr\Laravel\Exceptions\AuthenticationException;
use EzHr\Laravel\Exceptions\ConflictException;
use EzHr\Laravel\Exceptions\ConnectionException;
use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Exceptions\ForbiddenException;
use EzHr\Laravel\Exceptions\NotFoundException;
use EzHr\Laravel\Exceptions\RateLimitException;
use EzHr\Laravel\Exceptions\SdkDisabledException;
use EzHr\Laravel\Exceptions\ServerException;
use EzHr\Laravel\Exceptions\ValidationException;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Http\RequestOptions;
use EzHr\Laravel\Support\Download;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class ConnectorTest extends TestCase
{
    private function connector(): Connector
    {
        return $this->app->make(Connector::class);
    }

    public function test_every_call_carries_the_headers(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token('tok-9')), 'ezhr.test/v1/org/companies' => Http::response(['data' => []])]);
        $this->assertSame(['data' => []], $this->connector()->request('GET', '/v1/org/companies'));
        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/v1/org/companies')) {
                return false;
            }

            return $r->hasHeader('Authorization', 'Bearer tok-9')
                && $r->hasHeader('X-EzHr-App-Host', 'app.example.com')
                && str_starts_with($r->header('User-Agent')[0], 'ezhr-laravel/1.0.0 php/')
                && $r->hasHeader('Accept', 'application/json');
        });
    }

    public function test_query_values_are_sent_the_way_the_api_reads_them(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x*' => Http::response([])]);
        $this->connector()->request('GET', '/v1/x', ['archived' => true, 'active' => false, 'skip' => null, 'q' => 'a b&c', 'limit' => 5]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/x?archived=true&active=false&q=a%20b%26c&limit=5'));
    }

    public function test_an_empty_body_is_an_empty_object_not_a_list(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::response([], 200)]);
        $this->connector()->request('POST', '/v1/x', [], []);
        $this->connector()->request('POST', '/v1/x', [], ['a' => [1, 2], 'b' => 'é/x']);
        $bodies = [];
        Http::assertSent(function (Request $r) use (&$bodies) {
            if (str_ends_with($r->url(), '/v1/x')) {
                $bodies[] = $r->body();
            }

            return true;
        });
        $this->assertSame(['{}', '{"a":[1,2],"b":"é/x"}'], $bodies);
    }

    /**
     * @return iterable<string, array{int, string, string, class-string<EzHrException>}>
     */
    public static function errors(): iterable
    {
        yield 'forbidden' => [403, 'sdk_ip_not_allowed', 'IP', ForbiddenException::class];
        yield 'sdk disabled' => [403, 'sdk_disabled', 'off', SdkDisabledException::class];
        yield 'not found' => [404, 'not_found', 'gone', NotFoundException::class];
        yield 'conflict' => [409, 'sdk_key_revoked', 'state', ConflictException::class];
        yield 'precondition' => [412, 'stale', 'etag', ConflictException::class];
        yield 'validation' => [422, 'validation_failed', 'bad', ValidationException::class];
        yield 'bad request' => [400, 'bad_request', 'json', EzHrException::class];
        yield 'suspended' => [423, 'organization_suspended', 'susp', EzHrException::class];
    }

    #[DataProvider('errors')]
    public function test_errors_become_exceptions_with_code_fields_and_request_id(int $status, string $code, string $msg, string $class): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::response($this->error($code, $msg, ['name' => 'Enter a name.']), $status)]);
        try {
            $this->connector()->request('POST', '/v1/x', [], ['a' => 1]);
            $this->fail('no exception');
        } catch (EzHrException $e) {
            $this->assertSame($class, $e::class);
            $this->assertSame($status, $e->status());
            $this->assertSame($code, $e->errorCode());
            $this->assertSame($code, $e->code());
            $this->assertSame($status === 422 ? $msg.' (name: Enter a name.)' : $msg, $e->getMessage());
            $this->assertSame(['name' => 'Enter a name.'], $e->fields());
            $this->assertSame('req-1', $e->requestId());
        }
    }

    public function test_an_answer_that_is_not_the_envelope_still_makes_a_useful_exception(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::response('<html>bad gateway</html>', 500, ['X-Request-Id' => 'hdr-id'])]);
        try {
            $this->connector()->request('GET', '/v1/x');
        } catch (ServerException $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
            $this->assertSame('hdr-id', $e->requestId());
        }
    }

    public function test_a_cut_token_is_renewed_once_and_the_call_retried(): void
    {
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::sequence()->push($this->token('tok-1'))->push($this->token('tok-2')),
            'ezhr.test/v1/x' => Http::sequence()->push($this->error('sdk_token_stale'), 401)->push(['ok' => true]),
        ]);
        $this->assertSame(['ok' => true], $this->connector()->request('GET', '/v1/x'));
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/x') && $r->hasHeader('Authorization', 'Bearer tok-2'));
    }

    public function test_a_second_401_is_an_authentication_error(): void
    {
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::sequence()->push($this->token('tok-1'))->push($this->token('tok-2')),
            'ezhr.test/v1/x' => Http::response($this->error('sdk_key_revoked'), 401),
        ]);
        $this->expectException(AuthenticationException::class);
        $this->connector()->request('GET', '/v1/x');
    }

    public function test_get_is_retried_and_waits_with_backoff(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::sequence()->push('', 503)->push('', 502)->push(['ok' => 1])]);
        $this->assertSame(['ok' => 1], $this->connector()->request('GET', '/v1/x'));
        $this->assertCount(2, $this->sleeps);
        $this->assertGreaterThanOrEqual(200, $this->sleeps[0]);
        $this->assertGreaterThanOrEqual(400, $this->sleeps[1]);
    }

    public function test_a_failing_get_stops_after_the_configured_retries(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::response($this->error('internal'), 503)]);
        $this->expectThrown(fn () => $this->connector()->request('GET', '/v1/x'), ServerException::class);
        Http::assertSentCount(1 + 3); // the token, then 1 try and 2 retries
    }

    public function test_a_post_without_a_key_is_never_retried(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::response($this->error('internal'), 503)]);
        $this->expectThrown(fn () => $this->connector()->request('POST', '/v1/x', [], ['a' => 1]), ServerException::class);
        Http::assertSentCount(2);
        $this->assertSame([], $this->sleeps);
    }

    public function test_a_post_with_an_idempotency_key_is_retried_and_sends_the_key(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::sequence()->push('', 503)->push(['id' => 'a'], 201)]);
        $r = $this->connector()->request('POST', '/v1/x', [], ['a' => 1], RequestOptions::idempotencyKey('k-1'));
        $this->assertSame(['id' => 'a'], $r);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/x') && $r->hasHeader('Idempotency-Key', 'k-1'));
        $this->assertCount(1, $this->sleeps);
    }

    public function test_retry_after_is_honoured_for_429(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::sequence()->push($this->error('rate_limited'), 429, ['Retry-After' => '2'])->push([])]);
        $this->connector()->request('GET', '/v1/x');
        $this->assertSame([2000], $this->sleeps);
    }

    public function test_an_exhausted_429_carries_retry_after(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::response($this->error('rate_limited'), 429, ['Retry-After' => '7'])]);
        try {
            $this->connector()->request('GET', '/v1/x');
        } catch (RateLimitException $e) {
            $this->assertSame(7, $e->retryAfter());
        }
    }

    public function test_connection_errors_are_retried_for_safe_calls_only(): void
    {
        $boom = fn () => throw new HttpConnectionException('reset');
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => $boom]);
        $this->expectThrown(fn () => $this->connector()->request('GET', '/v1/x'), ConnectionException::class);
        $this->assertCount(2, $this->sleeps, 'a GET is retried');
        $this->sleeps = [];
        $this->expectThrown(fn () => $this->connector()->request('POST', '/v1/x', [], ['a' => 1]), ConnectionException::class);
        $this->assertSame([], $this->sleeps, 'a POST without a key is not');
    }

    public function test_files_come_back_as_downloads(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/pdf' => Http::response('%PDF-1.4 x', 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="payslip-11.pdf"'])]);
        $d = $this->connector()->request('GET', '/v1/pdf');
        $this->assertInstanceOf(Download::class, $d);
        $this->assertSame('%PDF-1.4 x', $d->body);
        $this->assertSame('application/pdf', $d->contentType);
        $this->assertSame('payslip-11.pdf', $d->filename);
        $dir = sys_get_temp_dir().'/ezhr-'.uniqid();
        mkdir($dir);
        $path = $d->saveTo($dir);
        $this->assertSame($dir.'/payslip-11.pdf', $path);
        $this->assertSame('%PDF-1.4 x', file_get_contents($path));
        unlink($path);
        rmdir($dir);
    }

    public function test_no_content_is_an_empty_array(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::response('', 204)]);
        $this->assertSame([], $this->connector()->request('DELETE', '/v1/x'));
    }

    public function test_the_last_etag_and_request_id_are_available_and_if_match_is_sent(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/x' => Http::response(['a' => 1], 200, ['ETag' => '"v7"', 'X-Request-Id' => 'rid-5'])]);
        $this->connector()->request('GET', '/v1/x');
        $this->assertSame(['status' => 200, 'etag' => '"v7"', 'requestId' => 'rid-5'], $this->connector()->lastResponse());
        $this->connector()->request('PUT', '/v1/x', [], ['a' => 2], RequestOptions::ifMatch('"v7"'));
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->hasHeader('If-Match', '"v7"'));
    }

    public function test_events_carry_no_body_and_no_token(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token('tok-secret')), 'ezhr.test/v1/x' => Http::response([], 200, ['X-Request-Id' => 'rid-1'])]);
        $seen = [];
        Event::listen(RequestSending::class, function (RequestSending $e) use (&$seen) {
            $seen[] = $e;
        });
        Event::listen(ResponseReceived::class, function (ResponseReceived $e) use (&$seen) {
            $seen[] = $e;
        });
        $this->connector()->request('POST', '/v1/x', [], ['password' => 'hunter2']);
        $this->assertCount(2, $seen);
        $this->assertSame(['POST', '/v1/x'], [$seen[0]->method, $seen[0]->path]);
        $this->assertSame([200, 'rid-1'], [$seen[1]->status, $seen[1]->requestId]);
        $this->assertStringNotContainsString('hunter2', serialize($seen));
        $this->assertStringNotContainsString('tok-secret', serialize($seen));
    }

    public function test_pages_follow_the_cursor_lazily(): void
    {
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/list*' => Http::sequence()
                ->push(['data' => [['id' => 1], ['id' => 2]], 'nextCursor' => 'c2'])
                ->push(['data' => [['id' => 3]], 'nextCursor' => 'c3'])
                ->push(['data' => [['id' => 4]]]),
        ]);
        $page = $this->connector()->page('/v1/list', ['status' => 'open']);
        $this->assertCount(2, $page);
        $this->assertSame('c2', $page->nextCursor());
        $this->assertTrue($page->hasMore());
        Http::assertSentCount(2); // the token and the first page: nothing more yet
        $ids = array_map(fn ($i) => $i['id'], iterator_to_array($page->all(), false));
        $this->assertSame([1, 2, 3, 4], $ids);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'cursor=c3') && str_contains($r->url(), 'status=open'));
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
