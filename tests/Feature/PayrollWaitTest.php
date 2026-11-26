<?php

namespace EzHr\Laravel\Tests\Feature;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Facades\EzHr;
use EzHr\Laravel\Http\Endpoint;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Http;

class PayrollWaitTest extends TestCase
{
    private function runs(string ...$statuses): void
    {
        $seq = Http::sequence();
        foreach ($statuses as $s) {
            $seq->push(['id' => 'r1', 'status' => $s, 'error' => $s === 'failed' ? 'No pay profile for 2 people' : null]);
        }
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/payroll/runs/r1' => $seq]);
    }

    public function test_it_polls_until_the_calculation_is_done(): void
    {
        $this->runs('calculating', 'calculating', 'review');
        $run = EzHr::payroll()->runs()->waitUntil('r1');
        $this->assertSame('review', $run['status']);
        $this->assertCount(2, $this->sleeps);
        $this->assertSame([500, 750], $this->sleeps, 'it backs off between polls');
    }

    public function test_it_returns_at_once_when_the_run_is_already_there(): void
    {
        $this->runs('approved');
        $this->assertSame('approved', EzHr::payroll()->runs()->waitUntil('r1', ['approved', 'finalized'])['status']);
        $this->assertSame([], $this->sleeps);
    }

    public function test_a_failed_run_throws_with_the_reason(): void
    {
        $this->runs('calculating', 'failed');
        try {
            EzHr::payroll()->runs()->waitUntil('r1');
            $this->fail('expected an exception');
        } catch (EzHrException $e) {
            $this->assertSame('pay_run_failed', $e->errorCode());
            $this->assertStringContainsString('No pay profile for 2 people', $e->getMessage());
        }
    }

    public function test_it_gives_up_after_the_timeout(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/payroll/runs/r1' => Http::response(['id' => 'r1', 'status' => 'calculating'])]);
        try {
            EzHr::payroll()->runs()->waitUntil('r1', ['review'], 3);
            $this->fail('expected a timeout');
        } catch (EzHrException $e) {
            $this->assertSame('pay_run_wait_timeout', $e->errorCode());
            $this->assertGreaterThanOrEqual(3000, array_sum($this->sleeps));
        }
    }

    public function test_it_is_not_an_endpoint_so_coverage_ignores_it(): void
    {
        $m = new \ReflectionMethod(EzHr::payroll()->runs(), 'waitUntil');
        $this->assertSame([], $m->getAttributes(Endpoint::class));
    }
}
