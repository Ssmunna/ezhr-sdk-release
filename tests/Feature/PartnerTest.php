<?php

namespace EzHr\Laravel\Tests\Feature;

use EzHr\Laravel\Exceptions\AuthenticationException;
use EzHr\Laravel\Exceptions\ConflictException;
use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Facades\EzHr;
use EzHr\Laravel\Partner\Contexts;
use EzHr\Laravel\Support\Settings;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

class PartnerTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('ezhr.partner_key', 'ezp_partner');
        $app['config']->set('ezhr.partner_secret', 'ezps_secret');
    }

    /** Fakes the three token exchanges with tokens that name what they are for, and any other route with the given answers. */
    private function fakeApi(array $routes = []): void
    {
        Http::fake($routes + [
            'ezhr.test/v1/partner/token' => Http::response($this->token('partner-tok')),
            'ezhr.test/v1/partner/tenants/*/users/*/token' => fn (Request $r) => Http::response($this->token('user-tok:'.urldecode(explode('/', parse_url($r->url(), PHP_URL_PATH))[4]).':'.urldecode(explode('/', parse_url($r->url(), PHP_URL_PATH))[6]))),
            'ezhr.test/v1/partner/tenants/*/token' => fn (Request $r) => Http::response($this->token('tenant-tok:'.urldecode(explode('/', parse_url($r->url(), PHP_URL_PATH))[4]))),
            'ezhr.test/v1/*' => Http::response(['data' => []]),
        ]);
    }

    /** @return list<Request> */
    private function sent(string $suffix = ''): array
    {
        $out = [];
        Http::assertSent(function (Request $r) use (&$out) {
            $out[] = $r;

            return true;
        });

        return array_values(array_filter($out, fn (Request $r) => $suffix === '' || str_ends_with($r->url(), $suffix)));
    }

    private function bearer(Request $r): string
    {
        return substr($r->header('Authorization')[0], 7);
    }

    public function test_the_partner_signs_in_once_and_its_calls_carry_the_partner_token(): void
    {
        $this->fakeApi();
        EzHr::partner()->tenants()->list();
        EzHr::partner()->tenants()->get('T-1');

        $this->assertCount(1, $this->sent('/v1/partner/token'));
        $this->assertSame(['partnerKey' => 'ezp_partner', 'secretKey' => 'ezps_secret'], $this->sent('/v1/partner/token')[0]->data());
        $calls = $this->sent('/tenants');
        $this->assertSame('partner-tok', $this->bearer($calls[0]));
    }

    public function test_a_tenant_client_asks_for_its_token_with_the_partner_token_and_keeps_it(): void
    {
        $this->fakeApi();
        EzHr::forTenant('T-1')->companies()->list();
        EzHr::forTenant('T-1')->employees()->list('c1');
        EzHr::forTenant('T-2')->companies()->list();

        $tenantTokens = $this->sent('/token');
        $paths = array_map(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH), $tenantTokens);
        $this->assertSame(['/v1/partner/token', '/v1/partner/tenants/T-1/token', '/v1/partner/tenants/T-2/token'], $paths, 'one partner token, one token per tenant, nothing twice');
        $this->assertSame('partner-tok', $this->bearer($tenantTokens[1]), 'the tenant token is asked for with the partner token');
        $orgCalls = $this->sent('/v1/org/companies');
        $this->assertSame('tenant-tok:T-1', $this->bearer($orgCalls[0]));
        $this->assertSame('tenant-tok:T-2', $this->bearer($orgCalls[1]), 'two tenants never share a token');
    }

    public function test_a_person_acts_with_their_own_token_and_reaches_me(): void
    {
        $this->fakeApi(['ezhr.test/v1/me/leave/balances' => Http::response(['types' => []])]);
        $me = EzHr::forTenant('T-1')->asUser('u-9');
        $me->me()->leave()->balances();
        $me->me()->leave()->balances();

        $this->assertCount(1, $this->sent('/users/u-9/token'));
        $call = $this->sent('/v1/me/leave/balances')[0];
        $this->assertSame('user-tok:T-1:u-9', $this->bearer($call));
        $this->assertSame('GET', $call->method());
    }

    public function test_me_is_only_for_a_person_and_a_person_needs_a_tenant(): void
    {
        $this->fakeApi();
        try {
            EzHr::forTenant('T-1')->me();
            $this->fail('a tenant client has no /me');
        } catch (EzHrException $e) {
            $this->assertStringContainsString('asUser', $e->getMessage());
        }
        try {
            EzHr::me();
            $this->fail('the plain client has no /me');
        } catch (EzHrException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(EzHrException::class);
        EzHr::asUser('u-1');
        // and nothing was sent for any of it
    }

    public function test_the_same_tenant_and_person_give_the_same_client(): void
    {
        $this->fakeApi();
        $this->assertSame(EzHr::forTenant('T-1'), EzHr::forTenant('T-1'));
        $this->assertNotSame(EzHr::forTenant('T-1'), EzHr::forTenant('T-2'));
        $this->assertSame(EzHr::forTenant('T-1')->asUser('u'), EzHr::forTenant('T-1')->asUser('u'));
    }

    public function test_ids_with_special_characters_are_encoded_in_the_token_paths(): void
    {
        $this->fakeApi();
        EzHr::forTenant('a b/c')->asUser('x y')->me()->get();
        $paths = array_map(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH), $this->sent('/token'));
        $this->assertContains('/v1/partner/tenants/a%20b%2Fc/users/x%20y/token', $paths);
    }

    public function test_a_cut_user_token_is_renewed_once_without_asking_for_a_new_partner_token(): void
    {
        $this->fakeApi(['ezhr.test/v1/me' => Http::sequence()
            ->push($this->error('sdk_token_stale', 'The key changed.'), 401)
            ->push(['employee' => ['id' => 'e1']])]);
        $out = EzHr::forTenant('T-1')->asUser('u-1')->me()->get();

        $this->assertSame('e1', $out['employee']['id']);
        $this->assertCount(2, $this->sent('/users/u-1/token'), 'the user token is asked for again');
        $this->assertCount(1, $this->sent('/v1/partner/token'), 'the partner token is still good');
    }

    public function test_a_wrong_partner_key_says_which_setting_to_check(): void
    {
        Http::fake(['ezhr.test/v1/partner/token' => Http::response($this->error('invalid_client', 'The partner key or secret key is not valid.'), 401)]);
        try {
            EzHr::partner()->tenants()->list();
            $this->fail('expected AuthenticationException');
        } catch (AuthenticationException $e) {
            $this->assertStringContainsString('EZHR_PARTNER_KEY', $e->getMessage());
            $this->assertSame('invalid_client', $e->errorCode());
        }
    }

    public function test_a_tenant_that_is_not_ready_is_a_clear_conflict(): void
    {
        $this->fakeApi(['ezhr.test/v1/partner/tenants/*/token' => Http::response($this->error('tenant_not_ready', 'The tenant is provisioning.'), 409)]);
        try {
            EzHr::forTenant('T-1')->companies()->list();
            $this->fail('expected ConflictException');
        } catch (ConflictException $e) {
            $this->assertSame('tenant_not_ready', $e->errorCode());
        }
    }

    public function test_partner_settings_name_their_env_vars(): void
    {
        config(['ezhr.partner_key' => null]);
        $this->app->forgetInstance(Settings::class);
        $this->app->forgetInstance(Contexts::class);
        $this->app->forgetInstance(\EzHr\Laravel\EzHr::class);
        Facade::clearResolvedInstance(\EzHr\Laravel\EzHr::class);
        $this->expectExceptionMessage('EZHR_PARTNER_KEY');
        EzHr::partner()->tenants()->list();
    }

    public function test_the_partner_api_does_the_documented_calls(): void
    {
        $this->fakeApi();
        EzHr::partner()->tenants()->create(['externalId' => 'T-1', 'name' => 'First', 'country' => 'AE', 'store' => ['externalId' => 'S-1', 'legalName' => 'First LLC', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1]]);
        EzHr::partner()->users()->link('T-1', 'u-1', ['employeeId' => 'e-1', 'roleKeys' => ['employee']]);
        EzHr::partner()->users()->unlink('T-1', 'u-1');
        EzHr::partner()->webhook()->set(['url' => 'https://app.example.com/hooks/ezhr']);
        EzHr::partner()->tenants()->suspend('T-1', ['reason' => 'unpaid']);

        $seen = array_map(fn (Request $r) => $r->method().' '.parse_url($r->url(), PHP_URL_PATH), $this->sent(''));
        foreach (['POST /v1/partner/tenants', 'PUT /v1/partner/tenants/T-1/users/u-1', 'DELETE /v1/partner/tenants/T-1/users/u-1', 'PUT /v1/partner/webhook', 'POST /v1/partner/tenants/T-1/suspend'] as $want) {
            $this->assertContains($want, $seen);
        }
    }

    public function test_the_fake_covers_partner_tenant_and_person_calls_without_a_server(): void
    {
        EzHr::fake([
            'POST /v1/partner/tenants' => ['id' => 'o1', 'externalId' => 'T-1', 'status' => 'provisioning'],
            'GET /v1/org/companies' => ['data' => [['id' => 'c1']]],
            'GET /v1/me/leave/balances' => ['types' => [['name' => 'Annual']]],
        ]);
        $this->assertSame('provisioning', EzHr::partner()->tenants()->create(['externalId' => 'T-1'])['status']);
        $this->assertSame('c1', EzHr::forTenant('T-1')->companies()->list()['data'][0]['id']);
        $this->assertSame('Annual', EzHr::forTenant('T-1')->asUser('u')->me()->leave()->balances()['types'][0]['name']);

        EzHr::assertSent('POST /v1/partner/tenants');
        EzHr::assertSent('GET /v1/me/leave/balances');
        EzHr::assertSentCount(3); // the token exchanges are not counted
    }
}
