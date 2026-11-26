<?php

namespace EzHr\Laravel\Tests\E2E;

use EzHr\Laravel\Exceptions\AuthenticationException;
use EzHr\Laravel\Exceptions\ForbiddenException;
use EzHr\Laravel\Exceptions\NotFoundException;
use EzHr\Laravel\Exceptions\SdkDisabledException;
use EzHr\Laravel\Exceptions\ValidationException;
use EzHr\Laravel\Facades\EzHr;
use EzHr\Laravel\Support\Download;
use PHPUnit\Framework\Attributes\Group;

#[Group('e2e')]
class E2ETest extends E2ETestCase
{
    /** @var array{cid: string, eid: string}|null */
    private static ?array $fixture = null;

    /** One company with one employee that every scenario uses. @return array{cid: string, eid: string} */
    private function fixture(): array
    {
        if (self::$fixture === null) {
            $cid = EzHr::companies()->create(['legalName' => 'E2E Trading LLC', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1])['id'];
            $eid = EzHr::employees()->create($cid, ['firstName' => 'Sara', 'lastName' => 'Khan', 'workEmail' => 'sara@e2e.test', 'joinedOn' => '2025-01-05'])['id'];
            self::$fixture = ['cid' => $cid, 'eid' => $eid];
        }

        return self::$fixture;
    }

    public function test_whoami_returns_the_organization_and_the_owner_permission_set(): void
    {
        $who = EzHr::connector()->request('GET', '/v1/sdk/whoami');
        $this->assertIsArray($who);
        $this->assertSame($this->env('EZHR_E2E_SLUG'), $who['organization']['slug']);
        $this->assertSame('all', $who['permissions']['payroll.manage']);
        $this->assertSame('all', $who['permissions']['org.users.manage']);
        $this->assertGreaterThan(30, count($who['permissions']));
    }

    public function test_company_structure_people_documents_and_audit(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->fixture();
        $dept = EzHr::companies()->departments()->create($cid, ['name' => 'Finance']);
        $this->assertSame('Finance', $dept['name']);
        $this->assertContains('Finance', array_column(EzHr::companies()->departments()->list($cid)['data'], 'name'));

        $pdf = tempnam(sys_get_temp_dir(), 'e2e');
        file_put_contents($pdf, '%PDF-1.4 e2e contract');
        $doc = EzHr::employees()->documents()->add($eid, ['kind' => 'Contract', 'name' => 'Employment contract', 'fileId' => $pdf]);
        unlink($pdf);
        $this->assertSame('Employment contract', $doc['name']);
        $this->assertCount(1, EzHr::employees()->documents()->list($eid)['data']);

        $page = EzHr::employees()->list($cid);
        $this->assertContains('Sara', array_column($page->items(), 'firstName'));

        foreach (array_column(EzHr::users()->list()['data'], 'email') as $email) {
            $this->assertStringNotContainsString('sdk.ezhr.invalid', $email, 'the key is not listed as a person');
        }
        $actors = array_column(EzHr::audit()->list(['limit' => 50])['data'], 'actorName');
        $this->assertTrue(count(array_filter($actors, fn ($a) => str_starts_with((string) $a, 'SDK · '))) > 0, 'the audit log names the key');
    }

    public function test_leave_and_attendance(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->fixture();
        $type = EzHr::leave()->types()->create($cid, ['name' => 'Study leave', 'daysPerYear' => 10, 'accrual' => 'monthly']);
        $rec = EzHr::leave()->record($cid, ['employeeId' => $eid, 'typeId' => $type['id'], 'startOn' => '2026-12-14', 'endOn' => '2026-12-15', 'reason' => 'Exam']);
        $this->assertSame(2, $rec['days']);
        $balance = collect(EzHr::leave()->employeeBalances($eid)['types'])->firstWhere('name', 'Study leave');
        $this->assertSame(2, $balance['used']);

        $shift = EzHr::attendance()->shifts()->create($cid, ['name' => 'Day', 'startsAt' => '09:00', 'endsAt' => '18:00']);
        $rota = EzHr::attendance()->rota()->apply($cid, ['employeeIds' => [$eid], 'from' => '2026-12-01', 'to' => '2026-12-07', 'pattern' => [$shift['id'], $shift['id'], '']]);
        $this->assertArrayHasKey('days', $rota);
    }

    public function test_a_pay_run_is_calculated_by_the_worker(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->fixture();
        EzHr::employees()->compensation()->set($eid, ['effectiveFrom' => '2025-01-05', 'currency' => 'AED', 'components' => ['basic' => 1000000, 'housing' => 300000]]);
        $run = EzHr::payroll()->runs()->create($cid, ['month' => '2026-11']);
        $this->assertSame('calculating', $run['status']);
        $done = EzHr::payroll()->runs()->waitUntil($run['id'], ['review'], 90);
        $this->assertSame('review', $done['status']);
        $items = EzHr::payroll()->runs()->items($run['id'])['data'];
        $this->assertCount(1, $items);
        // submitting is refused until the bank account is on file: the backend rule comes through as an exception
        try {
            EzHr::payroll()->runs()->submit($run['id']);
            $this->fail('the run should be blocked without a bank account');
        } catch (ValidationException $e) {
            $this->assertSame('run_blocked', $e->errorCode());
        }
    }

    public function test_expenses_assets_recruitment_training_and_reports(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->fixture();

        $cat = EzHr::expenses()->categories()->list($cid)['data'][0];
        $claim = EzHr::expenses()->record($cid, ['employeeId' => $eid, 'categoryId' => $cat['id'], 'what' => 'Taxi to client', 'spentOn' => '2026-11-10', 'amountMinor' => 4500]);
        $this->assertNotEmpty($claim['id']);

        $asset = EzHr::assets()->create($cid, ['tag' => 'LT-E2E', 'model' => 'ThinkPad']);
        EzHr::assets()->assign($asset['id'], ['employeeId' => $eid]);
        $this->assertCount(1, EzHr::assets()->forEmployee($eid)['data']);

        $job = EzHr::recruitment()->jobs()->create($cid, ['title' => 'Accountant', 'place' => 'Dubai']);
        $cand = EzHr::recruitment()->candidates()->create($cid, ['jobId' => $job['id'], 'name' => 'Omar Ali', 'email' => 'omar@example.com']);
        $this->assertSame('interview', EzHr::recruitment()->candidates()->move($cand['id'], ['stage' => 'interview'])['stage']);

        $course = EzHr::training()->courses()->create($cid, ['title' => 'Fire safety', 'minutes' => 45, 'mandatory' => true]);
        $this->assertSame(1, EzHr::training()->courses()->assign($course['id'], ['audience' => 'person', 'employeeId' => $eid])['assigned']);

        $key = EzHr::reports()->list($cid)['data'][0]['key'];
        $this->assertArrayHasKey('title', EzHr::reports()->get($cid, $key));
        $csv = EzHr::reports()->export($cid, $key, ['format' => 'csv']);
        $this->assertInstanceOf(Download::class, $csv);
        $this->assertStringContainsString('csv', $csv->contentType);
        $this->assertGreaterThan(0, $csv->size());
    }

    public function test_the_backend_validation_comes_through_with_its_fields(): void
    {
        ['cid' => $cid] = $this->fixture();
        try {
            EzHr::companies()->departments()->create($cid, []);
            $this->fail('expected a validation error');
        } catch (ValidationException $e) {
            $this->assertSame(['name'], array_keys($e->fields()));
        }
    }

    public function test_the_sdk_cannot_reach_routes_meant_for_people_or_key_management(): void
    {
        try {
            EzHr::connector()->request('GET', '/v1/me');
            $this->fail('/v1/me must be refused');
        } catch (ForbiddenException $e) {
            $this->assertSame('sdk_route_not_allowed', $e->errorCode());
        }
        $this->expectException(ForbiddenException::class);
        EzHr::connector()->request('GET', '/v1/org/sdk-keys');
    }

    public function test_a_wrong_secret_is_refused(): void
    {
        $this->useKey($this->env('EZHR_CLIENT_KEY'), 'ezs_not-the-secret');
        $this->expectException(AuthenticationException::class);
        EzHr::connector()->request('GET', '/v1/sdk/whoami');
    }

    public function test_regenerating_a_key_cuts_the_old_secret_and_revoking_ends_the_key(): void
    {
        $made = $this->ownerCall('POST', '/v1/org/sdk-keys', ['name' => 'E2E rotate', 'domain' => 'e2e.test']);
        $id = $made['key']['id'];
        $this->useKey($made['key']['clientKey'], $made['secretKey']);
        $this->assertArrayHasKey('organization', EzHr::connector()->request('GET', '/v1/sdk/whoami')); // token now cached

        $new = $this->ownerCall('POST', "/v1/org/sdk-keys/{$id}/regenerate");
        try {
            EzHr::connector()->request('GET', '/v1/sdk/whoami'); // the cached token is cut; the SDK asks again with the old secret
            $this->fail('the old secret must not work after a regenerate');
        } catch (AuthenticationException $e) {
            $this->assertSame('invalid_client', $e->errorCode());
        }
        $this->useKey($made['key']['clientKey'], $new['secretKey']);
        $this->assertArrayHasKey('organization', EzHr::connector()->request('GET', '/v1/sdk/whoami'));

        $this->ownerCall('POST', "/v1/org/sdk-keys/{$id}/revoke");
        $this->expectException(AuthenticationException::class);
        EzHr::connector()->request('GET', '/v1/sdk/whoami');
    }

    public function test_turning_the_sdk_off_in_platform_admin_stops_a_live_token(): void
    {
        $this->assertArrayHasKey('organization', EzHr::connector()->request('GET', '/v1/sdk/whoami')); // token cached
        $this->sdkSwitch('off');
        try {
            EzHr::connector()->request('GET', '/v1/sdk/whoami');
            $this->fail('a live token must stop when the SDK is switched off');
        } catch (SdkDisabledException $e) {
            $this->assertSame('sdk_disabled', $e->errorCode());
        } finally {
            $this->sdkSwitch('on');
        }
        $this->assertArrayHasKey('organization', EzHr::connector()->request('GET', '/v1/sdk/whoami'));
    }

    public function test_a_key_of_another_organization_sees_only_its_own_data(): void
    {
        $mine = $this->fixture()['cid'];
        $this->useKey($this->env('EZHR_E2E2_CLIENT_KEY'), $this->env('EZHR_E2E2_SECRET_KEY'));
        $other = array_column(EzHr::companies()->list()['data'], 'id');
        $this->assertNotContains($mine, $other);
        $this->expectException(NotFoundException::class);
        EzHr::companies()->get($mine);
    }
}
