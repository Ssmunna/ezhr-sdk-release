<?php

namespace EzHr\Laravel\Tests\Feature;

use EzHr\Laravel\Exceptions\NotFoundException;
use EzHr\Laravel\Exceptions\ValidationException;
use EzHr\Laravel\Facades\EzHr;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;

class FakeTest extends TestCase
{
    public function test_a_faked_call_answers_from_the_array_and_can_be_asserted(): void
    {
        EzHr::fake([
            'GET /v1/companies/{cid}/employees' => ['data' => [['id' => 'e1', 'code' => 'EMP-1']]],
            'POST /v1/org/companies' => fn (Request $r) => ['id' => 'c1', 'legalName' => $r['legalName']],
        ]);

        $page = EzHr::employees()->list('c9');
        $this->assertSame('EMP-1', $page->items()[0]['code']);
        $created = EzHr::companies()->create(['legalName' => 'Acme']);
        $this->assertSame(['id' => 'c1', 'legalName' => 'Acme'], $created);

        EzHr::assertSent('GET /v1/companies/c9/employees');
        EzHr::assertSent('GET /v1/companies/{cid}/employees', 1);
        EzHr::assertSent('POST /v1/org/companies');
        EzHr::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['legalName'] === 'Acme');
        EzHr::assertNotSent('DELETE /v1/org/companies/{id}');
        EzHr::assertSentCount(2); // the token exchange is not counted
    }

    public function test_it_needs_no_configuration(): void
    {
        config(['ezhr.base_url' => null, 'ezhr.client_key' => null, 'ezhr.secret_key' => null]);
        EzHr::fake(['GET /v1/org/plan' => ['name' => 'Starter']]);
        $this->assertSame('Starter', EzHr::organization()->plan()['name']);
    }

    public function test_a_call_you_did_not_fake_says_so(): void
    {
        EzHr::fake();
        try {
            EzHr::roles()->list();
            $this->fail('expected an exception');
        } catch (NotFoundException $e) {
            $this->assertSame('not_faked', $e->errorCode());
            $this->assertStringContainsString('GET /v1/org/roles', $e->getMessage());
        }
    }

    public function test_a_status_or_error_can_be_faked_with_http_response(): void
    {
        EzHr::fake(['POST /v1/org/companies' => Http::response(['error' => ['code' => 'validation_failed', 'message' => 'Check.', 'fields' => ['legalName' => 'Required']]], 422)]);
        try {
            EzHr::companies()->create([]);
            $this->fail('expected an exception');
        } catch (ValidationException $e) {
            $this->assertSame(['legalName' => 'Required'], $e->fields());
        }
    }

    public function test_assertions_fail_when_nothing_matches(): void
    {
        EzHr::fake(['GET /v1/org/roles' => ['data' => []]]);
        EzHr::assertNothingSent();
        EzHr::roles()->list();
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('GET /v1/org/roles');
        EzHr::assertSent('POST /v1/org/roles');
    }

    public function test_a_bad_key_is_rejected_early(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EzHr::fake(['/v1/org/roles' => []]);
    }
}
