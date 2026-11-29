<?php

namespace EzHr\Laravel\Tests\E2E;

use EzHr\Laravel\Exceptions\AuthenticationException;
use EzHr\Laravel\Exceptions\ConflictException;
use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Exceptions\ForbiddenException;
use EzHr\Laravel\Exceptions\NotFoundException;
use EzHr\Laravel\Exceptions\ValidationException;
use EzHr\Laravel\Facades\EzHr;
use EzHr\Laravel\Http\Endpoint;
use EzHr\Laravel\Partner\Contexts;
use EzHr\Laravel\Support\FileUploader;
use PHPUnit\Framework\Attributes\Group;

/**
 * The whole SaaS flow against a real backend: a partner signs a tenant up, adds stores, links its people, and its people
 * work through their own tokens with EZ HR enforcing their roles. Prepared by sdk/scripts/e2e.sh.
 */
#[Group('e2e')]
class PartnerE2ETest extends E2ETestCase
{
    private const T = 'e2e-tenant-1';

    private static bool $made = false;

    /** @var array{cid: string, manager: string, employee: string, other: string} */
    private static array $ids = [];

    private function store(string $ext = 'S-1'): array
    {
        return ['externalId' => $ext, 'legalName' => "Store {$ext} LLC", 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1];
    }

    /** One tenant with a manager, their employee and a colleague, all linked, and a leave type. Made once. */
    private function tenant(): array
    {
        if (self::$made) {
            return self::$ids;
        }
        $created = EzHr::partner()->tenants()->create(['externalId' => self::T, 'name' => 'E2E Tenant', 'country' => 'AE', 'store' => $this->store()]);
        $this->assertSame('provisioning', $created['status']);
        $active = EzHr::partner()->tenants()->waitUntilActive(self::T, 90);
        $this->assertSame('partner', $active['planId']);

        $t = EzHr::forTenant(self::T);
        $cid = $t->companies()->list()['data'][0]['id'];
        $manager = $t->employees()->create($cid, ['firstName' => 'Mona', 'lastName' => 'Manager', 'workEmail' => 'mona@e2e-t1.test', 'joinedOn' => '2025-01-05'])['id'];
        $employee = $t->employees()->create($cid, ['firstName' => 'Eli', 'lastName' => 'Employee', 'workEmail' => 'eli@e2e-t1.test', 'joinedOn' => '2025-01-05', 'managerId' => $manager])['id'];
        $other = $t->employees()->create($cid, ['firstName' => 'Omar', 'lastName' => 'Other', 'workEmail' => 'omar@e2e-t1.test', 'joinedOn' => '2025-01-05'])['id'];
        $t->leave()->types()->create($cid, ['name' => 'E2E annual', 'daysPerYear' => 20, 'accrual' => 'upfront']);

        $users = EzHr::partner()->users();
        $users->link(self::T, 'u-manager', ['employeeId' => $manager, 'roleKeys' => ['line_manager', 'employee'], 'companyIds' => [$cid]]);
        $users->link(self::T, 'u-employee', ['employeeId' => $employee]);
        $users->link(self::T, 'u-other', ['employeeId' => $other]);

        self::$made = true;

        return self::$ids = ['cid' => $cid, 'manager' => $manager, 'employee' => $employee, 'other' => $other];
    }

    public function test_a_tenant_is_made_idempotently_and_its_first_store_is_a_company(): void
    {
        $ids = $this->tenant();
        $again = EzHr::partner()->tenants()->create(['externalId' => self::T, 'name' => 'E2E Tenant', 'country' => 'AE', 'store' => $this->store()]);
        $this->assertSame('active', $again['status'], 'the same id gives the tenant that exists, not a second one');
        $this->assertSame(1, EzHr::partner()->tenants()->get(self::T)['companies']);
        $company = EzHr::forTenant(self::T)->companies()->get($ids['cid']);
        $this->assertSame('Store S-1 LLC', $company['legalName']);
        $this->assertSame('S-1', EzHr::partner()->stores()->get(self::T, 'S-1')['externalId']);
    }

    public function test_the_tenant_client_is_the_organization_but_has_no_me(): void
    {
        $this->tenant();
        $t = EzHr::forTenant(self::T);
        $this->assertNotEmpty($t->organization()->plan());
        $audit = array_column($t->audit()->list(['limit' => 50])['data'], 'actorName');
        $this->assertNotEmpty(array_filter($audit, fn ($a) => str_starts_with((string) $a, 'Partner · ')), 'the audit log names the partner');
        try {
            $t->me();
            $this->fail('a tenant client has no me()');
        } catch (EzHrException $e) {
            $this->assertStringContainsString('asUser', $e->getMessage());
        }
        try { // and the backend refuses it too
            $t->connector()->request('GET', '/v1/me');
            $this->fail('/v1/me must be refused for the tenant token');
        } catch (ForbiddenException $e) {
            $this->assertSame('sdk_route_not_allowed', $e->errorCode());
        }
    }

    public function test_an_employee_applies_for_leave_and_their_manager_approves_it(): void
    {
        $ids = $this->tenant();
        $emp = EzHr::forTenant(self::T)->asUser('u-employee');
        $mgr = EzHr::forTenant(self::T)->asUser('u-manager');
        $other = EzHr::forTenant(self::T)->asUser('u-other');

        $this->assertSame('Eli', $emp->me()->employee()->get()['firstName']);
        $type = collect(EzHr::forTenant(self::T)->leave()->types()->list($ids['cid'])['data'])->firstWhere('name', 'E2E annual')['id'];
        $request = $emp->me()->leave()->apply(['typeId' => $type, 'startOn' => '2026-12-14', 'endOn' => '2026-12-14', 'reason' => 'Rest']);
        $this->assertSame('pending', $request['status'], 'it goes through the approval workflow');

        $inbox = $mgr->approvals()->list()['data'];
        $this->assertCount(1, $inbox, 'it waits for the manager');
        $this->assertSame([], $other->approvals()->list()['data'], 'and for nobody else');
        try {
            $emp->approvals()->decide($inbox[0]['id'], ['decision' => 'approve']);
            $this->fail('an employee cannot approve their own request');
        } catch (EzHrException $e) {
            $this->assertContains($e->status(), [403, 404]);
        }
        $mgr->approvals()->decide($inbox[0]['id'], ['decision' => 'approve', 'comment' => 'Enjoy']);

        $mine = collect($emp->me()->leave()->requests()['data'])->firstWhere('id', $request['id']);
        $this->assertSame('approved', $mine['status']);
        $this->assertNotEmpty($emp->me()->notifications()->list()->items(), 'the employee is told');
    }

    public function test_a_person_has_only_their_own_roles(): void
    {
        $ids = $this->tenant();
        $emp = EzHr::forTenant(self::T)->asUser('u-employee');
        foreach ([
            fn () => $emp->companies()->create(['legalName' => 'Nope LLC', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1]),
            fn () => $emp->audit()->list(),
            fn () => $emp->employees()->compensation()->get($ids['manager']),
            fn () => $emp->security()->save(['sessionDays' => 30, 'require2fa' => false, 'ipAllowList' => [], 'idleMinutes' => 30]),
        ] as $call) {
            try {
                $call();
                $this->fail('an employee reached an HR route');
            } catch (EzHrException $e) {
                $this->assertContains($e->status(), [403, 404]);
            }
        }
        foreach ([fn () => $emp->connector()->request('POST', '/v1/me/password', [], ['currentPassword' => 'x', 'newPassword' => 'y']), fn () => $emp->connector()->request('GET', '/v1/me/sessions')] as $call) {
            try {
                $call();
                $this->fail('a managed person has no password or sessions');
            } catch (ForbiddenException $e) {
                $this->assertSame('sdk_route_not_allowed', $e->errorCode());
            }
        }
    }

    public function test_a_store_can_copy_the_setup_of_another(): void
    {
        $ids = $this->tenant();
        $t = EzHr::forTenant(self::T);
        $t->expenses()->categories()->create($ids['cid'], ['name' => 'E2E taxi', 'limitMinor' => 5000]);
        $second = EzHr::partner()->stores()->create(self::T, $this->store('S-2') + ['copyFrom' => 'S-1']);
        $this->assertContains('E2E taxi', array_column($t->expenses()->categories()->list($second['id'])['data'], 'name'));
        $this->assertContains('E2E annual', array_column($t->leave()->types()->list($second['id'])['data'], 'name'));
        $this->assertSame([], $t->employees()->list($second['id'])->items(), 'no people are copied');
        $again = EzHr::partner()->stores()->create(self::T, $this->store('S-2'));
        $this->assertSame($second['id'], $again['id'], 'the same store id is the same store');
        $this->assertCount(2, EzHr::partner()->stores()->list(self::T)['data']);
        EzHr::partner()->stores()->close(self::T, 'S-2');
    }

    public function test_one_partner_never_sees_the_tenants_of_another(): void
    {
        $this->tenant();
        $this->usePartner($this->env('EZHR_E2E_PARTNER2_KEY'), $this->env('EZHR_E2E_PARTNER2_SECRET'));
        $this->assertSame([], EzHr::partner()->tenants()->list()->items());
        foreach ([fn () => EzHr::partner()->tenants()->get(self::T), fn () => EzHr::partner()->stores()->list(self::T), fn () => EzHr::forTenant(self::T)->companies()->list(), fn () => EzHr::forTenant(self::T)->asUser('u-employee')->me()->get()] as $call) {
            try {
                $call();
                $this->fail("partner B reached partner A's tenant");
            } catch (NotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        // the same external id is free for another partner and is another organization
        EzHr::partner()->tenants()->create(['externalId' => self::T, 'name' => 'Mine', 'country' => 'AE', 'store' => $this->store()]);
        $mine = EzHr::partner()->tenants()->waitUntilActive(self::T, 90);
        $this->assertSame('Mine', $mine['name']);
    }

    public function test_validation_and_quota_come_through(): void
    {
        $this->tenant();
        try {
            EzHr::partner()->tenants()->create(['externalId' => 'bad id', 'name' => 'X', 'country' => 'AE', 'store' => $this->store()]);
            $this->fail('expected a validation error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('externalId', $e->fields());
        }
        try {
            EzHr::partner()->users()->link(self::T, 'u-employee', ['employeeId' => self::$ids['manager']]);
            $this->fail('one SaaS user, one person');
        } catch (ConflictException $e) {
            $this->assertSame('user_linked_elsewhere', $e->errorCode());
        }
    }

    public function test_suspend_and_unlink_stop_live_tokens_at_once(): void
    {
        $this->tenant();
        $emp = EzHr::forTenant(self::T)->asUser('u-other');
        $this->assertNotEmpty($emp->me()->get()); // a live token is cached now

        EzHr::partner()->users()->unlink(self::T, 'u-other');
        try {
            $emp->me()->get();
            $this->fail('an unlinked person must stop');
        } catch (EzHrException $e) {
            $this->assertContains($e->status(), [401, 403]);
        }
        EzHr::partner()->users()->link(self::T, 'u-other', ['employeeId' => self::$ids['other']]);
        $this->assertNotEmpty(EzHr::forTenant(self::T)->asUser('u-other')->me()->get(), 'linking again brings the access back');

        $t = EzHr::forTenant(self::T);
        $this->assertNotEmpty($t->companies()->list());
        EzHr::partner()->tenants()->suspend(self::T, ['reason' => 'e2e']);
        try {
            $t->companies()->list();
            $this->fail('a suspended tenant must stop');
        } catch (EzHrException $e) {
            $this->assertGreaterThanOrEqual(400, $e->status());
        }
        EzHr::partner()->tenants()->resume(self::T);
        $this->assertNotEmpty($t->companies()->list());
    }

    public function test_a_revoked_partner_key_ends_every_token_made_with_it(): void
    {
        $this->tenant();
        $this->usePartner($this->env('EZHR_E2E_PARTNER_KEY2'), $this->env('EZHR_E2E_PARTNER_SECRET2'));
        $this->assertNotEmpty(EzHr::forTenant(self::T)->companies()->list(), 'the second key works');
        $this->assertNotEmpty(EzHr::forTenant(self::T)->asUser('u-employee')->me()->get());

        exec($this->env('EZHR_E2E_PARTNER_REVOKE').' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        foreach ([fn () => EzHr::forTenant(self::T)->companies()->list(), fn () => EzHr::forTenant(self::T)->asUser('u-employee')->me()->get(), fn () => EzHr::partner()->tenants()->list()] as $call) {
            try {
                $call();
                $this->fail('a revoked key must end its tokens');
            } catch (AuthenticationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->usePartner($this->env('EZHR_PARTNER_KEY'), $this->env('EZHR_PARTNER_SECRET'));
        $this->assertNotEmpty(EzHr::partner()->tenants()->list()->items(), 'the first key is unaffected');
    }

    public function test_the_webhook_can_be_set_and_its_secret_is_shown_once(): void
    {
        $this->tenant();
        $set = EzHr::partner()->webhook()->set(['url' => 'https://127.0.0.1:9/hooks/ezhr']);
        $this->assertStringStartsWith('whsec_', $set['secret']);
        $again = EzHr::partner()->webhook()->set(['url' => 'https://127.0.0.1:9/hooks/ezhr']);
        $this->assertArrayNotHasKey('secret', $again);
        $this->assertTrue(EzHr::partner()->webhook()->get()['hasSecret']);
        $test = EzHr::partner()->webhook()->test();
        $this->assertFalse($test['delivered'], 'nothing listens on that port, and the answer says so');
        $this->assertNotEmpty(EzHr::partner()->webhook()->deliveries()['data']);
        EzHr::partner()->webhook()->set(['url' => '']);
    }

    /**
     * Every partner and self-service method, called once with ids that do not exist: none may be refused (401, 403) or
     * crash the backend (5xx). A 404, 409 or 422 is fine: the route is there and the token is let in.
     */
    public function test_every_partner_and_self_service_operation_is_reachable_with_its_own_token(): void
    {
        $this->tenant();
        $ext = 'e2e-sweep';
        EzHr::partner()->tenants()->create(['externalId' => $ext, 'name' => 'Sweep', 'country' => 'AE', 'store' => $this->store()]);
        EzHr::partner()->tenants()->waitUntilActive($ext, 90);
        $t = EzHr::forTenant($ext);
        $cid = $t->companies()->list()['data'][0]['id'];
        $eid = $t->employees()->create($cid, ['firstName' => 'Sam', 'lastName' => 'Sweep', 'workEmail' => 'sam@e2e-sweep.test', 'joinedOn' => '2025-01-05'])['id'];
        EzHr::partner()->users()->link($ext, 'u-sweep', ['employeeId' => $eid]);
        $person = EzHr::forTenant($ext)->asUser('u-sweep');

        $uploader = $this->app->make(FileUploader::class);
        $dir = (string) realpath(__DIR__.'/../../src/Resources');
        $bad = [];
        $count = 0;
        $partnerConnector = $this->app->make(Contexts::class)->partnerConnector();
        foreach (['Me' => $person->connector(), 'Partner' => $partnerConnector] as $group => $connector) {
            $classes = ['EzHr\\Laravel\\Resources\\'.$group];
            foreach (glob($dir.'/'.$group.'/*.php') ?: [] as $file) {
                $classes[] = 'EzHr\\Laravel\\Resources\\'.$group.'\\'.basename($file, '.php');
            }
            foreach ($classes as $c) {
                foreach ((new \ReflectionClass($c))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                    if ($m->getDeclaringClass()->getName() !== $c || $m->getAttributes(Endpoint::class) === []) {
                        continue;
                    }
                    $args = [];
                    foreach ($m->getParameters() as $p) {
                        if ($p->isOptional()) {
                            break;
                        }
                        $args[] = (string) $p->getType() === 'array' ? [] : '00000000-0000-4000-8000-00000000dead';
                    }
                    $count++;
                    try {
                        (new $c($connector, $uploader))->{$m->getName()}(...$args);
                    } catch (EzHrException $e) {
                        if (in_array($e->status(), [401, 403, 0], true) || $e->status() >= 500) {
                            $bad[] = sprintf('%s::%s -> %d %s %s', $c, $m->getName(), $e->status(), $e->errorCode(), $e->getMessage());
                        }
                    }
                }
            }
        }
        $this->assertGreaterThanOrEqual(78, $count, 'the sweep must reach every partner and self-service method');
        $this->assertSame([], $bad, "These operations are refused or crash:\n".implode("\n", $bad));
    }
}
