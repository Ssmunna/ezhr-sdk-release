<?php

namespace EzHr\Laravel\Tests\Feature;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Facades\EzHr;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Http;

class PartnerWaitTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('ezhr.partner_key', 'ezp_partner');
        $app['config']->set('ezhr.partner_secret', 'ezps_secret');
    }

    private function tenant(string ...$statuses): void
    {
        $seq = Http::sequence();
        foreach ($statuses as $s) {
            $seq->push(['id' => 'o1', 'externalId' => 'T-1', 'status' => $s, 'error' => $s === 'failed' ? 'The database could not be made.' : '']);
        }
        Http::fake(['ezhr.test/v1/partner/token' => Http::response($this->token()), 'ezhr.test/v1/partner/tenants/T-1' => $seq]);
    }

    public function test_it_polls_until_the_tenant_is_active(): void
    {
        $this->tenant('provisioning', 'provisioning', 'active');
        $this->assertSame('active', EzHr::partner()->tenants()->waitUntilActive('T-1')['status']);
        $this->assertSame([500, 750], $this->sleeps, 'it backs off between polls');
    }

    public function test_it_returns_at_once_for_a_tenant_that_is_ready(): void
    {
        $this->tenant('active');
        $this->assertSame('active', EzHr::partner()->tenants()->waitUntilActive('T-1')['status']);
        $this->assertSame([], $this->sleeps);
    }

    public function test_a_failed_tenant_throws_with_the_reason(): void
    {
        $this->tenant('provisioning', 'failed');
        try {
            EzHr::partner()->tenants()->waitUntilActive('T-1');
            $this->fail('expected an exception');
        } catch (EzHrException $e) {
            $this->assertSame('tenant_failed', $e->errorCode());
            $this->assertStringContainsString('The database could not be made.', $e->getMessage());
        }
    }

    public function test_it_gives_up_after_the_timeout(): void
    {
        $this->tenant(...array_fill(0, 40, 'provisioning'));
        try {
            EzHr::partner()->tenants()->waitUntilActive('T-1', 2);
            $this->fail('expected an exception');
        } catch (EzHrException $e) {
            $this->assertSame('tenant_wait_timeout', $e->errorCode());
        }
    }
}
