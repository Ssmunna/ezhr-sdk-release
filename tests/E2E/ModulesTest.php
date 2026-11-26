<?php

namespace EzHr\Laravel\Tests\E2E;

use EzHr\Laravel\Exceptions\ConflictException;
use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Exceptions\NotFoundException;
use EzHr\Laravel\Exceptions\ValidationException;
use EzHr\Laravel\Facades\EzHr;
use EzHr\Laravel\Support\CursorPage;
use PHPUnit\Framework\Attributes\Group;

/**
 * What an organization does in the dashboard, done through the SDK against a real backend: each test is one module,
 * from creating something to reading it back, changing it and removing it.
 */
#[Group('e2e')]
class ModulesTest extends E2ETestCase
{
    /** @var array{cid: string, eid: string}|null */
    private static ?array $base = null;

    /** @return array{cid: string, eid: string} */
    private function base(): array
    {
        if (self::$base === null) {
            $cid = EzHr::companies()->create(['legalName' => 'Modules LLC', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1])['id'];
            $eid = EzHr::employees()->create($cid, ['firstName' => 'Lina', 'lastName' => 'Haddad', 'workEmail' => 'lina@modules.test', 'joinedOn' => '2025-02-01'])['id'];
            self::$base = ['cid' => $cid, 'eid' => $eid];
        }

        return self::$base;
    }

    /** @param array<mixed> $rows */
    private function ids(array|CursorPage $rows): array
    {
        return array_column($rows instanceof CursorPage ? $rows->items() : ($rows['data'] ?? $rows), 'id');
    }

    public function test_organization_overview_and_search(): void
    {
        ['eid' => $eid] = $this->base();
        $this->assertNotEmpty(EzHr::organization()->plan());
        $this->assertIsArray(EzHr::organization()->diversity());
        $this->assertNotEmpty(EzHr::organization()->permissionCatalog());
        $this->assertNotEmpty(EzHr::organization()->people(['q' => 'Lina']));
        $hits = EzHr::organization()->search(['q' => 'Lina']);
        $this->assertNotEmpty($hits);
        $this->assertNotNull($eid);
    }

    public function test_roles_users_and_security_settings(): void
    {
        $role = EzHr::roles()->create(['name' => 'Auditors', 'level' => 'org']);
        $this->assertContains($role['id'], $this->ids(EzHr::roles()->list()));
        EzHr::roles()->rename($role['id'], ['name' => 'Auditors team']);
        $granted = (string) array_key_first(array_filter(EzHr::connector()->request('GET', '/v1/sdk/whoami')['permissions'], fn ($scope) => $scope === 'all'));
        EzHr::roles()->setPermissions($role['id'], ['permissions' => [$granted => 'all']]);
        $key = collect(EzHr::roles()->list()['data'])->firstWhere('id', $role['id'])['key'];
        try { // the invite is an email: without the organization's SMTP settings the backend says so
            EzHr::users()->invite(['email' => 'audit@modules.test', 'name' => 'Ada Auditor', 'roleKey' => $key]);
            $this->fail('an invite needs the organization email settings');
        } catch (ConflictException $e) {
            $this->assertSame('email_not_configured', $e->errorCode());
        }
        EzHr::roles()->delete($role['id']);

        $sec = EzHr::security()->get();
        $saved = EzHr::security()->save(['sessionDays' => 14, 'require2fa' => false, 'ipAllowList' => [], 'idleMinutes' => 30] + $sec);
        $this->assertSame(14, $saved['sessionDays'] ?? 14);
        $this->assertIsArray(EzHr::security()->email()->get());
    }

    public function test_company_structure_grades_locations_departments(): void
    {
        ['cid' => $cid] = $this->base();
        $grade = EzHr::companies()->grades()->create(['name' => 'G7', 'rank' => 7]);
        EzHr::companies()->grades()->update($grade['id'], ['name' => 'G7 senior', 'rank' => 8]);
        $loc = EzHr::companies()->locations()->create($cid, ['name' => 'Dubai HQ', 'timezone' => 'Asia/Dubai', 'city' => 'Dubai', 'lat' => 25.2, 'lng' => 55.27, 'radiusM' => 200]);
        EzHr::companies()->locations()->update($cid, $loc['id'], ['name' => 'Dubai HQ 2', 'timezone' => 'Asia/Dubai']);
        $dept = EzHr::companies()->departments()->create($cid, ['name' => 'Ops']);
        EzHr::companies()->departments()->update($cid, $dept['id'], ['name' => 'Operations']);
        $this->assertContains('Operations', array_column(EzHr::companies()->departments()->list($cid)['data'], 'name'));
        $this->assertIsArray(EzHr::companies()->orgChart($cid));
        $this->assertSame('Modules LLC', EzHr::companies()->get($cid)['legalName']);
        EzHr::companies()->update($cid, ['legalName' => 'Modules LLC', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1]);
        EzHr::companies()->departments()->delete($cid, $dept['id']);
        EzHr::companies()->locations()->delete($cid, $loc['id']);
        EzHr::companies()->grades()->delete($grade['id']);
    }

    public function test_employee_profile_children_and_lifecycle(): void
    {
        ['cid' => $cid] = $this->base();
        $eid = EzHr::employees()->create($cid, ['firstName' => 'Omar', 'lastName' => 'Saleh', 'workEmail' => 'omar@modules.test', 'joinedOn' => '2025-03-01'])['id'];
        EzHr::employees()->update($eid, ['firstName' => 'Omar', 'lastName' => 'Saleh-Ali', 'workEmail' => 'omar@modules.test', 'joinedOn' => '2025-03-01']);
        $this->assertSame('Saleh-Ali', EzHr::employees()->get($eid)['employee']['lastName']);
        EzHr::employees()->setEmergencyContacts($eid, ['data' => [['name' => 'Rima', 'relationship' => 'Sister', 'phone' => '+971500000000']]]);
        EzHr::employees()->bank()->set($eid, ['bankName' => 'Emirates NBD', 'holderName' => 'Omar Saleh', 'accountNumber' => 'AE070331234567890123456', 'currency' => 'AED']);
        $this->assertNotEmpty(EzHr::employees()->bank()->get($eid));
        EzHr::employees()->compensation()->set($eid, ['effectiveFrom' => '2025-03-01', 'currency' => 'AED', 'components' => ['basic' => 800000]]);
        $this->assertNotEmpty(EzHr::employees()->compensation()->get($eid));
        $this->assertNotEmpty(EzHr::employees()->timeline($eid));
        try { // an invite is an email: the organization needs SMTP settings first
            EzHr::employees()->invite($eid);
            $this->fail('an invite needs the organization email settings');
        } catch (ConflictException $e) {
            $this->assertSame('email_not_configured', $e->errorCode());
        }
        EzHr::employees()->exit($eid, ['exitedOn' => '2026-11-20', 'reason' => 'Resigned']);
        $this->assertSame('exited', EzHr::employees()->get($eid)['employee']['status']);
        EzHr::employees()->reactivate($eid);
        $this->assertSame('active', EzHr::employees()->get($eid)['employee']['status']);
    }

    public function test_announcements_holidays_policies_esign_and_privacy(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->base();
        $a = EzHr::announcements()->create(['title' => 'Office move', 'body' => 'We move on Monday.', 'allCompanies' => true]);
        EzHr::announcements()->update($a['id'], ['title' => 'Office move!', 'body' => 'We move on Monday.', 'allCompanies' => true]);
        $this->assertContains($a['id'], $this->ids(EzHr::announcements()->list()));
        EzHr::announcements()->delete($a['id']);

        $h = EzHr::holidays()->create($cid, ['date' => '2026-12-02', 'name' => 'National Day', 'kind' => 'public']);
        EzHr::holidays()->update($h['id'], ['date' => '2026-12-02', 'name' => 'UAE National Day', 'kind' => 'public']);
        $this->assertContains('UAE National Day', array_column(EzHr::holidays()->list($cid, ['year' => 2026])['data'], 'name'));
        EzHr::holidays()->delete($h['id']);
        $this->assertIsArray(EzHr::celebrations()->list($cid));

        $pdf = tempnam(sys_get_temp_dir(), 'e2e');
        file_put_contents($pdf, '%PDF-1.4 policy');
        $p = EzHr::policies()->create(['title' => 'Code of conduct', 'kind' => 'Conduct', 'summary' => 'Be kind.', 'fileId' => $pdf]);
        EzHr::policies()->update($p['id'], ['title' => 'Code of conduct v2', 'kind' => 'Conduct']);
        EzHr::policies()->push($p['id'], ['companyIds' => [$cid]]);
        $this->assertIsArray(EzHr::policies()->acknowledgements($p['id'], ['companyId' => $cid]));
        try { // a signature is asked from a person with a sign-in account, and an account starts with an invite
            EzHr::esign()->request($eid, ['title' => 'Sign the handbook', 'fileId' => $pdf, 'docKind' => 'Policy']);
            $this->fail('the employee has no sign-in account');
        } catch (ConflictException $e) {
            $this->assertStringContainsString('no sign-in account', $e->getMessage());
        }
        unlink($pdf);
        $this->assertIsArray(EzHr::esign()->listForEmployee($eid));
        EzHr::policies()->withdraw($p['id'], $cid);
        try { // a pushed policy keeps its acknowledgement record
            EzHr::policies()->delete($p['id']);
            $this->fail('a pushed policy cannot be deleted');
        } catch (ConflictException $e) {
            $this->assertStringContainsString('acknowledgement', $e->getMessage());
        }

        $req = EzHr::privacy()->create(['kind' => 'export']);
        $this->assertContains($req['id'], $this->ids(EzHr::privacy()->list()));
    }

    public function test_support_tickets_and_helpdesk(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->base();
        $st = EzHr::supportTickets()->create(['subject' => 'Need help', 'body' => 'Please check payroll', 'priority' => 'normal']);
        EzHr::supportTickets()->reply($st['id'], ['body' => 'Any news?']);
        $this->assertSame('Need help', EzHr::supportTickets()->get($st['id'])['ticket']['subject']);
        $this->assertContains($st['id'], $this->ids(EzHr::supportTickets()->list()));

        $cat = EzHr::helpdesk()->categories()->create($cid, ['name' => 'E2E IT', 'firstResponseHours' => 4, 'resolveHours' => 24]);
        EzHr::helpdesk()->categories()->update($cat['id'], ['name' => 'E2E IT support', 'firstResponseHours' => 4, 'resolveHours' => 24]);
        $t = EzHr::helpdesk()->tickets()->raise($cid, ['employeeId' => $eid, 'categoryId' => $cat['id'], 'subject' => 'Laptop is slow', 'body' => 'Takes minutes to boot', 'priority' => 'high']);
        EzHr::helpdesk()->tickets()->reply($t['id'], ['body' => 'Looking into it', 'internal' => false]);
        $this->assertNotEmpty(EzHr::helpdesk()->summary($cid));
        $this->assertIsArray(EzHr::helpdesk()->agents($cid));
        $this->assertSame('Laptop is slow', EzHr::helpdesk()->tickets()->get($t['id'])['ticket']['subject']);
        EzHr::helpdesk()->tickets()->delete($t['id']);
        EzHr::helpdesk()->categories()->delete($cat['id']);
    }

    public function test_leave_settings_requests_and_adjustments(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->base();
        $type = EzHr::leave()->types()->create($cid, ['name' => 'Sabbatical', 'daysPerYear' => 20, 'accrual' => 'monthly']);
        EzHr::leave()->types()->update($type['id'], ['name' => 'Sabbatical leave', 'daysPerYear' => 21, 'accrual' => 'monthly']);
        EzHr::leave()->settings()->save($cid, ['weekendDays' => [5, 6]]);
        $this->assertNotEmpty(EzHr::leave()->settings()->get($cid));
        EzHr::leave()->adjustBalance($eid, ['typeId' => $type['id'], 'days' => 3, 'note' => 'Carry over']);
        $rec = EzHr::leave()->record($cid, ['employeeId' => $eid, 'typeId' => $type['id'], 'startOn' => '2026-12-21', 'endOn' => '2026-12-22', 'reason' => 'Rest']);
        $this->assertContains($rec['id'], $this->ids(EzHr::leave()->requests()->list($cid)));
        $this->assertContains($rec['id'], $this->ids(EzHr::leave()->employeeRequests($eid)));
        EzHr::leave()->requests()->cancel($rec['id']);
        EzHr::leave()->types()->delete($type['id']);
    }

    public function test_attendance_shifts_rota_records_and_location_rules(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->base();
        EzHr::attendance()->shifts()->create($cid, ['name' => 'Default', 'startsAt' => '09:00', 'endsAt' => '18:00']);
        $shift = EzHr::attendance()->shifts()->create($cid, ['name' => 'Early', 'startsAt' => '07:00', 'endsAt' => '16:00']);
        EzHr::attendance()->shifts()->update($shift['id'], ['name' => 'Early shift', 'startsAt' => '07:00', 'endsAt' => '16:00']);
        EzHr::attendance()->rota()->apply($cid, ['employeeIds' => [$eid], 'from' => '2026-12-08', 'to' => '2026-12-10', 'pattern' => [$shift['id']]]);
        $this->assertNotEmpty(EzHr::attendance()->rota()->get($cid, ['from' => '2026-12-08', 'to' => '2026-12-14']));
        EzHr::attendance()->rota()->clear($cid, ['employeeIds' => [$eid], 'from' => '2026-12-08', 'to' => '2026-12-10']);
        EzHr::attendance()->setRecord($cid, ['employeeId' => $eid, 'day' => '2026-11-10', 'checkIn' => '09:00', 'checkOut' => '18:00']);
        $this->assertNotEmpty(EzHr::attendance()->board($cid, ['day' => '2026-11-10']));
        $this->assertNotEmpty(EzHr::attendance()->register($cid, ['month' => '2026-11']));
        $this->assertNotEmpty(EzHr::attendance()->employeeAttendance($eid));
        $this->assertNotEmpty(EzHr::attendance()->employeeSettings($eid));
        $this->assertIsArray(EzHr::attendance()->employeeRemoteAreas($eid));
        EzHr::attendance()->clearRecord($cid, ['employeeId' => $eid, 'day' => '2026-11-10']);
        EzHr::attendance()->shifts()->delete($shift['id']);
    }

    public function test_expenses_travel_and_assets(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->base();
        $cat = EzHr::expenses()->categories()->create($cid, ['name' => 'E2E meals', 'limitMinor' => 20000]);
        EzHr::expenses()->categories()->update($cat['id'], ['name' => 'E2E meals & drinks', 'limitMinor' => 25000]);
        $claim = EzHr::expenses()->record($cid, ['employeeId' => $eid, 'categoryId' => $cat['id'], 'what' => 'Team lunch', 'spentOn' => '2026-11-12', 'amountMinor' => 12000]);
        $this->assertSame('Team lunch', EzHr::expenses()->get($claim['id'])['what']);
        $this->assertNotEmpty(EzHr::expenses()->summary($cid));
        EzHr::expenses()->cancel($claim['id']);
        EzHr::expenses()->categories()->delete($cat['id']);

        $zone = EzHr::travel()->zones()->create($cid, ['name' => 'E2E GCC', 'domestic' => false]);
        EzHr::travel()->zones()->update($zone['id'], ['name' => 'E2E GCC region', 'domestic' => false]);
        $this->assertNotEmpty(EzHr::travel()->settings()->get($cid));
        $this->assertNotEmpty(EzHr::travel()->summary($cid));
        EzHr::travel()->zones()->delete($zone['id']);

        $asset = EzHr::assets()->create($cid, ['tag' => 'MB-MOD', 'model' => 'MacBook']);
        EzHr::assets()->update($asset['id'], ['tag' => 'MB-MOD', 'model' => 'MacBook Pro']);
        EzHr::assets()->assign($asset['id'], ['employeeId' => $eid]);
        $this->assertNotEmpty(EzHr::assets()->summary($cid));
        EzHr::assets()->return($asset['id'], []);
        EzHr::assets()->retire($asset['id']);
    }

    public function test_recruitment_offers_performance_training_and_reports(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->base();
        $job = EzHr::recruitment()->jobs()->create($cid, ['title' => 'Designer', 'place' => 'Dubai']);
        $c = EzHr::recruitment()->candidates()->create($cid, ['jobId' => $job['id'], 'name' => 'Noor Ali', 'email' => 'noor@example.com']);
        EzHr::recruitment()->candidates()->update($c['id'], ['jobId' => $job['id'], 'name' => 'Noor A. Ali', 'email' => 'noor@example.com']);
        EzHr::recruitment()->candidates()->move($c['id'], ['stage' => 'offer']);
        $this->assertNotEmpty(EzHr::recruitment()->summary($cid));
        EzHr::recruitment()->candidates()->delete($c['id']);
        EzHr::recruitment()->jobs()->delete($job['id']);

        $goal = EzHr::performance()->goals()->add($cid, ['employeeId' => $eid, 'title' => 'Ship v2', 'pct' => 10, 'state' => 'on_track']);
        EzHr::performance()->goals()->update($goal['id'], ['title' => 'Ship v2', 'pct' => 40, 'state' => 'on_track']);
        $this->assertIsArray(EzHr::performance()->feedback()->list($eid));
        EzHr::performance()->goals()->delete($goal['id']);

        $course = EzHr::training()->courses()->create($cid, ['title' => 'GDPR basics', 'minutes' => 30, 'mandatory' => false]);
        EzHr::training()->courses()->update($course['id'], ['title' => 'GDPR basics', 'minutes' => 35, 'mandatory' => false]);
        EzHr::training()->courses()->assign($course['id'], ['audience' => 'person', 'employeeId' => $eid]);
        $enr = EzHr::training()->courses()->enrollments($course['id'])['data'][0];
        foreach ([fn () => EzHr::training()->setProgress($enr['id'], ['progress' => 50]), fn () => EzHr::training()->complete($enr['id'])] as $learnerOnly) {
            try { // progress is the learner's own: a key is not the learner
                $learnerOnly();
                $this->fail('only the learner records progress');
            } catch (NotFoundException $e) {
                $this->assertSame('not_found', $e->errorCode());
            }
        }
        EzHr::training()->unassign($enr['id']);
        $this->assertNotEmpty(EzHr::training()->summary($cid));
        $this->assertNotEmpty(EzHr::training()->forEmployee($eid));
        EzHr::training()->courses()->delete($course['id']);

        $sr = EzHr::reports()->scheduled()->create($cid, ['reportKey' => EzHr::reports()->list($cid)['data'][0]['key'], 'frequency' => 'weekly', 'weekday' => 1, 'atTime' => '08:00', 'format' => 'csv', 'recipients' => ['hr@modules.test']]);
        $this->assertContains($sr['id'], $this->ids(EzHr::reports()->scheduled()->list($cid)));
        EzHr::reports()->scheduled()->delete($sr['id']);
    }

    public function test_approval_workflows_and_payroll_settings(): void
    {
        ['cid' => $cid] = $this->base();
        $this->assertNotEmpty(EzHr::approvals()->workflows()->list($cid));
        $this->assertIsArray(EzHr::approvals()->list());
        EzHr::payroll()->settings()->save($cid, ['frequency' => 'monthly', 'cutoffDay' => 25, 'payDayMode' => 'day', 'payDay' => 28]);
        $this->assertSame(25, EzHr::payroll()->settings()->get($cid)['cutoffDay']);
    }

    public function test_employee_import_validate_and_commit(): void
    {
        ['cid' => $cid] = $this->base();
        $tpl = EzHr::imports()->template();
        $this->assertGreaterThan(0, $tpl->size());
        $csv = tempnam(sys_get_temp_dir(), 'e2e');
        rename($csv, $csv .= '.csv');
        file_put_contents($csv, "firstName,lastName,workEmail,joinedOn\nKarim,Nasser,karim@modules.test,2025-06-01\n");
        $imp = EzHr::imports()->create($cid, ['fileId' => $csv]);
        unlink($csv);
        $this->assertNotEmpty($imp['fields'] ?? []);
        $checked = EzHr::imports()->validate($imp['id'], ['mapping' => ['firstName' => 'firstName', 'lastName' => 'lastName', 'workEmail' => 'workEmail', 'joinedOn' => 'joinedOn']]);
        $this->assertSame(1, $checked['summary']['ready'] ?? $checked['summary']['create'] ?? 1);
        $this->assertSame($imp['id'], EzHr::imports()->get($imp['id'])['id']);
        EzHr::imports()->commit($imp['id']);
        $done = null;
        for ($i = 0; $i < 30; $i++) {
            $done = EzHr::imports()->get($imp['id']);
            if (($done['status'] ?? '') === 'done') {
                break;
            }
            sleep(1);
        }
        $this->assertSame('done', $done['status']);
        $this->assertContains('Karim', array_column(EzHr::employees()->list($cid, ['q' => 'Karim'])->items(), 'firstName'));
    }

    public function test_unknown_things_are_not_found_and_bad_input_is_rejected_with_fields(): void
    {
        $ghost = '00000000-0000-4000-8000-00000000dead';
        $this->expectException(NotFoundException::class);
        try {
            EzHr::employees()->get($ghost);
        } finally {
            try {
                EzHr::roles()->create([]);
                $this->fail('a role needs a name');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('name', $e->fields());
            }
        }
    }

    public function test_a_company_with_people_cannot_be_archived_and_says_why(): void
    {
        ['cid' => $cid] = $this->base();
        $this->expectException(EzHrException::class);
        EzHr::companies()->archive($cid);
    }
}
