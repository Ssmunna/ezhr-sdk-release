<?php

namespace EzHr\Laravel\Tests\Unit;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\EzHr;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

class FileUploaderTest extends TestCase
{
    public function test_upload_asks_puts_and_confirms(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ezhr');
        file_put_contents($path, 'hello bytes');
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/files' => Http::response(['fileId' => 'f-1', 'uploadUrl' => 'https://files.test/put/f-1?sig=abc', 'headers' => ['x-amz-meta-org' => 'o1'], 'expiresIn' => 300], 201),
            'files.test/*' => Http::response('', 200),
            'ezhr.test/v1/files/f-1/confirm' => Http::response(['id' => 'f-1', 'status' => 'ready']),
        ]);

        $file = $this->app->make(EzHr::class)->files()->upload($path, 'document', 'contract.txt', 'text/plain');
        $this->assertSame(['id' => 'f-1', 'status' => 'ready'], $file);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/files') && $r->data() === ['kind' => 'document', 'filename' => 'contract.txt', 'contentType' => 'text/plain', 'sizeBytes' => 11]);
        Http::assertSent(function (Request $r) {
            if ($r->method() !== 'PUT') {
                return false;
            }

            return $r->url() === 'https://files.test/put/f-1?sig=abc'
                && $r->body() === 'hello bytes'
                && $r->hasHeader('x-amz-meta-org', 'o1')
                && ! $r->hasHeader('Authorization')       // the store gets no EZ HR token
                && ! $r->hasHeader('X-EzHr-App-Host');
        });
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/files/f-1/confirm') && $r->body() === '{}');
        unlink($path);
    }

    public function test_an_uploaded_file_keeps_its_name_and_type(): void
    {
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/files' => Http::response(['fileId' => 'f-2', 'uploadUrl' => 'https://files.test/put/f-2'], 201),
            'files.test/*' => Http::response('', 200),
            'ezhr.test/v1/files/f-2/confirm' => Http::response(['id' => 'f-2']),
        ]);
        $this->app->make(EzHr::class)->files()->upload(UploadedFile::fake()->createWithContent('cv.pdf', '%PDF'), 'cv');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/files') && $r->data()['filename'] === 'cv.pdf' && $r->data()['kind'] === 'cv' && $r->data()['sizeBytes'] === 4);
    }

    public function test_a_refused_upload_and_a_missing_file_are_errors(): void
    {
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/files' => Http::response(['fileId' => 'f-3', 'uploadUrl' => 'https://files.test/put/f-3'], 201),
            'files.test/*' => Http::response('denied', 403),
        ]);
        $path = tempnam(sys_get_temp_dir(), 'ezhr');
        file_put_contents($path, 'x');
        try {
            $this->app->make(EzHr::class)->files()->upload($path);
            $this->fail('expected an exception');
        } catch (EzHrException $e) {
            $this->assertStringContainsString('HTTP 403', $e->getMessage());
        }
        unlink($path);

        $this->expectException(EzHrException::class);
        $this->app->make(EzHr::class)->files()->upload('/no/such/file.pdf');
    }
}
