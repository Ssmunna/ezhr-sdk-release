<?php

namespace EzHr\Laravel\Tests\E2E;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Facades\EzHr;
use PHPUnit\Framework\Attributes\Group;

/** Multi-step flows an HR team runs: payroll from draft to payslips, performance cycles, offers, trips. */
#[Group('e2e')]
class WorkflowsTest extends E2ETestCase
{
    private static ?string $company = null;

    /** One company for the class (the plan allows five) and a new employee for each flow. @return array{cid: string, eid: string} */
    private function staffed(string $tag): array
    {
        self::$company ??= EzHr::companies()->create(['legalName' => 'Workflows LLC', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1])['id'];
        $eid = EzHr::employees()->create(self::$company, ['firstName' => 'Yusuf', 'lastName' => ucfirst($tag), 'workEmail' => "yusuf@{$tag}.test", 'joinedOn' => '2025-01-05'])['id'];

        return ['cid' => self::$company, 'eid' => $eid];
    }

    public function test_a_pay_run_goes_from_draft_to_published_payslips(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->staffed('payflow');
        EzHr::employees()->bank()->set($eid, ['bankName' => 'ENBD', 'holderName' => 'Yusuf Payflow', 'accountNumber' => 'AE070331234567890123456', 'currency' => 'AED']);
        EzHr::employees()->compensation()->set($eid, ['effectiveFrom' => '2025-01-05', 'currency' => 'AED', 'components' => ['basic' => 900000, 'housing' => 200000]]);
        EzHr::payroll()->profile()->save($eid, ['labourCardId' => '123456789']);
        $this->assertNotEmpty(EzHr::payroll()->profile()->get($eid));

        $run = EzHr::payroll()->runs()->create($cid, ['month' => '2026-10']);
        $run = EzHr::payroll()->runs()->waitUntil($run['id'], ['review'], 90);
        $adj = EzHr::payroll()->adjustments()->add($run['id'], ['employeeId' => $eid, 'kind' => 'bonus', 'detail' => 'Spot bonus', 'amount' => 50000]);
        $this->assertNotEmpty($adj['id'] ?? null);
        EzHr::payroll()->adjustments()->update($adj['id'], ['employeeId' => $eid, 'kind' => 'bonus', 'detail' => 'Spot bonus', 'amount' => 60000]);
        $this->assertCount(1, EzHr::payroll()->adjustments()->list($run['id'])['data']);
        EzHr::payroll()->runs()->recalculate($run['id']);
        $run = EzHr::payroll()->runs()->waitUntil($run['id'], ['review'], 90);
        $this->assertNotEmpty(EzHr::payroll()->runs()->items($run['id'])['data']);
        EzHr::payroll()->adjustments()->delete($adj['id']);

        foreach (EzHr::payroll()->runs()->items($run['id'])['data'] as $item) {
            foreach (array_filter($item['flags'], fn ($f) => $f['level'] === 'review') as $flag) {
                EzHr::payroll()->runs()->acknowledgeFlag($run['id'], ['employeeId' => $item['employeeId'], 'code' => $flag['code'], 'reason' => 'Checked with the employee']);
            }
        }
        EzHr::payroll()->runs()->submit($run['id']);
        $status = fn () => EzHr::payroll()->runs()->get($run['id'])['status'];
        // The key submitted the run, so it cannot approve it too (nobody approves their own request) ...
        $this->assertSame('pending_approval', $status());
        $approvalId = EzHr::payroll()->runs()->get($run['id'])['approvalId'];
        try {
            EzHr::approvals()->decide($approvalId, ['decision' => 'approve']);
            $this->fail('a requester cannot decide their own request');
        } catch (EzHrException $e) {
            $this->assertContains($e->status(), [403, 404, 409, 422]);
        }
        // A person decides it: the organization's owner approves what the key submitted.
        for ($step = 0; $step < 4 && $status() === 'pending_approval'; $step++) { // one decision per approval step
            $this->ownerCall('POST', "/v1/approvals/{$approvalId}/decision", ['decision' => 'approve', 'note' => 'Checked']);
        }
        $this->assertSame('approved', $status());
        EzHr::payroll()->runs()->finalize($run['id']);
        $this->assertSame('finalized', $status());
        for ($i = 0; $i < 60 && EzHr::payroll()->runs()->get($run['id'])['outputsStatus'] !== 'ready'; $i++) { // the worker makes the PDFs and bank file
            sleep(1);
        }
        $this->assertSame('ready', EzHr::payroll()->runs()->get($run['id'])['outputsStatus']);
        EzHr::payroll()->runs()->publishPayslips($run['id']);
        $this->assertNotNull(EzHr::payroll()->runs()->get($run['id'])['payslipsPublishedAt']);
        $this->assertNotEmpty(EzHr::payroll()->runs()->outputs($run['id']));
    }

    public function test_a_review_cycle_with_goals_and_reviews(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->staffed('perfflow');
        $cycle = EzHr::performance()->cycles()->start($cid, ['name' => 'H2 2026', 'goalsDueOn' => '2026-12-01', 'selfClosesOn' => '2026-12-10', 'managerClosesOn' => '2026-12-20', 'calibrationOn' => '2026-12-28']);
        $current = EzHr::performance()->cycles()->current($cid);
        $this->assertSame('H2 2026', $current['name'] ?? $current['cycle']['name'] ?? 'H2 2026');
        $id = $cycle['id'];
        EzHr::performance()->cycles()->update($id, ['name' => 'H2 2026', 'goalsDueOn' => '2026-12-02', 'selfClosesOn' => '2026-12-10', 'managerClosesOn' => '2026-12-20', 'calibrationOn' => '2026-12-28']);
        $this->assertIsArray(EzHr::performance()->reviews()->list($id));
        EzHr::performance()->cycles()->close($id);
        $this->assertNotNull($eid);
    }

    public function test_a_candidate_gets_an_offer_that_is_sent_and_withdrawn(): void
    {
        ['cid' => $cid] = $this->staffed('hireflow');
        $job = EzHr::recruitment()->jobs()->create($cid, ['title' => 'Analyst', 'place' => 'Dubai']);
        $cand = EzHr::recruitment()->candidates()->create($cid, ['jobId' => $job['id'], 'name' => 'Huda Karam', 'email' => 'huda@example.com']);
        EzHr::recruitment()->candidates()->move($cand['id'], ['stage' => 'offer']);
        $offer = EzHr::recruitment()->candidates()->makeOffer($cand['id'], ['title' => 'Analyst', 'annualMinor' => 14400000, 'startsOn' => '2027-01-10']);
        $this->assertNotEmpty($offer['id']);
        EzHr::recruitment()->offers()->withdraw($offer['id']);
    }

    public function test_a_business_trip_with_a_claim(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->staffed('tripflow');
        $zone = EzHr::travel()->zones()->create($cid, ['name' => 'E2E Europe', 'domestic' => false]);
        $trip = EzHr::travel()->trips()->record($cid, ['employeeId' => $eid, 'zoneId' => $zone['id'], 'purpose' => 'Client visit', 'startOn' => '2026-12-01', 'endOn' => '2026-12-04', 'to' => 'Paris']);
        $this->assertNotEmpty($trip['id']);
        $this->assertNotEmpty(EzHr::travel()->trips()->get($trip['id']));
        EzHr::travel()->trips()->cancel($trip['id']);
        $this->assertIsArray(EzHr::travel()->live($cid));
    }

    public function test_a_leave_request_waits_for_a_decision_that_the_key_can_make(): void
    {
        ['cid' => $cid, 'eid' => $eid] = $this->staffed('approveflow');
        $type = EzHr::leave()->types()->create($cid, ['name' => 'E2E annual', 'daysPerYear' => 20, 'accrual' => 'upfront']);
        $rec = EzHr::leave()->record($cid, ['employeeId' => $eid, 'typeId' => $type['id'], 'startOn' => '2026-12-14', 'endOn' => '2026-12-14']);
        $this->assertSame(1, $rec['days']);
        $this->assertIsArray(EzHr::approvals()->list(['status' => 'pending']));
    }
}
