<?php

namespace EzHr\Laravel\Tests\Feature;

use EzHr\Laravel\EzHr;
use EzHr\Laravel\Facades\EzHr as Facade;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Http\Endpoint;
use EzHr\Laravel\Resources\Companies\Departments;
use EzHr\Laravel\Support\CursorPage;
use EzHr\Laravel\Support\Download;
use EzHr\Laravel\Support\FileUploader;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;

/**
 * Checks every resource method that calls EZ HR, with no backend: it sends the HTTP method and the path named by
 * its #[Endpoint] (parameters URL-encoded, in order), passes the query or body through unchanged, and returns what
 * its return type says. The cases come from the classes themselves, so a new method is covered as soon as it exists.
 */
class ResourcesTest extends TestCase
{
    /** Methods that are not one API call: they have no #[Endpoint]. */
    private const NOT_ENDPOINTS = ['upload'];

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function endpoints(): array
    {
        $out = [];
        $dir = (string) realpath(__DIR__.'/../../src/Resources');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'Resource.php') {
                continue;
            }
            $class = 'EzHr\\Laravel\\Resources\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($dir) + 1, -4));
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->getDeclaringClass()->getName() !== $class || $m->isConstructor()) {
                    continue;
                }
                if ($m->getAttributes(Endpoint::class) !== []) {
                    $out[substr($class, 22).'::'.$m->getName()] = [$class, $m->getName()];
                }
            }
        }
        ksort($out);

        return $out;
    }

    #[DataProvider('endpoints')]
    public function test_each_method_sends_the_request_its_endpoint_names(string $class, string $method): void
    {
        $ref = new ReflectionMethod($class, $method);
        $endpoint = $ref->getAttributes(Endpoint::class)[0]->newInstance();
        $returns = (string) $ref->getReturnType();

        preg_match_all('/\{(\w+)\}/', $endpoint->path(), $m);
        $values = [];
        $expectedPath = $endpoint->path();
        foreach ($m[1] as $name) {
            $values[$name] = "{$name} a/b&c";           // slash, space and ampersand must all be encoded
            $expectedPath = str_replace('{'.$name.'}', rawurlencode($values[$name]), $expectedPath);
        }
        $hasBody = in_array($endpoint->method(), ['POST', 'PUT', 'PATCH'], true);
        $extra = $hasBody ? ['name' => 'N', 'list' => [1, 2], 'nested' => ['a' => true]] : ['q' => 'x y', 'flag' => true];

        $json = str_contains($returns, 'Download') ? ['text/csv', "a,b\n1,2"] : null;
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/*' => $json !== null
                ? Http::response($json[1], 200, ['Content-Type' => $json[0], 'Content-Disposition' => 'attachment; filename="f.csv"'])
                : Http::response(['data' => [['id' => 1]], 'nextCursor' => 'c2']),
        ]);

        $factory = fn (string $c) => new $c($this->app->make(Connector::class), $this->app->make(FileUploader::class));
        $target = $factory($class);
        $result = $target->{$method}(...array_values($values), ...[$extra]);

        $sent = null;
        Http::assertSent(function (Request $r) use (&$sent) {
            if (! str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/sdk/token')) {
                $sent = $r;
            }

            return true;
        });
        $this->assertNotNull($sent, "{$class}::{$method} sent nothing");
        $this->assertSame($endpoint->method(), $sent->method());
        $this->assertSame($expectedPath, parse_url($sent->url(), PHP_URL_PATH), 'path');
        if ($hasBody) {
            $this->assertSame($extra, json_decode($sent->body(), true), 'body');
        } else {
            parse_str((string) parse_url($sent->url(), PHP_URL_QUERY), $q);
            $this->assertSame(['q' => 'x y', 'flag' => 'true'], $q, 'query');
        }

        $this->assertTrue(
            match (true) {
                str_contains($returns, 'CursorPage') => $result instanceof CursorPage,
                str_contains($returns, 'Download') => $result instanceof Download,
                default => is_array($result),
            },
            "{$class}::{$method} returned ".get_debug_type($result).' but is declared '.$returns,
        );
    }

    public function test_every_resource_is_reachable_from_the_facade_and_children_are_reused(): void
    {
        $this->assertInstanceOf(Departments::class, Facade::companies()->departments());
        $this->assertSame(Facade::companies()->departments(), Facade::companies()->departments());
        $this->assertSame(Facade::employees(), $this->app->make(EzHr::class)->employees());
        foreach (['organization', 'roles', 'users', 'security', 'audit', 'privacy', 'companies', 'employees', 'files', 'imports', 'policies', 'esign', 'announcements', 'holidays', 'celebrations', 'supportTickets'] as $accessor) {
            $this->assertIsObject(Facade::$accessor(), $accessor);
        }
    }

    public function test_lists_with_a_cursor_come_back_as_pages_that_continue(): void
    {
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/companies/c1/employees*' => Http::sequence()
                ->push(['data' => [['id' => 'e1']], 'nextCursor' => 'cur2'])
                ->push(['data' => [['id' => 'e2']]]),
        ]);
        $ids = array_column(iterator_to_array(Facade::employees()->list('c1', ['status' => 'active'])->all(), false), 'id');
        $this->assertSame(['e1', 'e2'], $ids);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'cursor=cur2') && str_contains($r->url(), 'status=active'));
    }

    public function test_the_import_template_is_a_download(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/imports/employees/template' => Http::response("name,email\n", 200, ['Content-Type' => 'text/csv'])]);
        $d = Facade::imports()->template();
        $this->assertInstanceOf(Download::class, $d);
        $this->assertSame("name,email\n", $d->body);
    }

    public function test_a_local_file_in_a_body_is_uploaded_and_replaced_by_its_id(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ezhr');
        file_put_contents($path, '%PDF-1.4');
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/files' => Http::response(['fileId' => 'f-9', 'uploadUrl' => 'https://files.test/p/f-9'], 201),
            'files.test/*' => Http::response('', 200),
            'ezhr.test/v1/files/f-9/confirm' => Http::response(['id' => 'f-9']),
            'ezhr.test/v1/employees/e1/documents' => Http::response(['id' => 'd1'], 201),
        ]);
        Facade::employees()->documents()->add('e1', ['kind' => 'Contract', 'name' => 'Contract', 'fileId' => $path]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/files') && $r->data()['kind'] === 'document');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/employees/e1/documents') && $r->data() === ['kind' => 'Contract', 'name' => 'Contract', 'fileId' => 'f-9']);
        unlink($path);
    }

    public function test_an_uploaded_file_and_an_import_file_use_their_own_kind(): void
    {
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/files' => Http::response(['fileId' => 'f-8', 'uploadUrl' => 'https://files.test/p/f-8'], 201),
            'files.test/*' => Http::response('', 200),
            'ezhr.test/v1/files/f-8/confirm' => Http::response(['id' => 'f-8']),
            'ezhr.test/v1/companies/c1/imports/employees' => Http::response(['id' => 'i1'], 201),
        ]);
        Facade::imports()->create('c1', ['fileId' => UploadedFile::fake()->createWithContent('people.csv', "name\nAnn\n")]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/files') && $r->data()['kind'] === 'import' && $r->data()['filename'] === 'people.csv');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/imports/employees') && $r->data() === ['fileId' => 'f-8']);
    }

    public function test_an_existing_file_id_or_a_missing_path_is_sent_as_it_is(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/org/policies' => Http::response(['id' => 'p1'], 201)]);
        $id = '0192c3a4-5b6d-7e8f-9a0b-1c2d3e4f5a6b';
        Facade::policies()->create(['name' => 'Leave', 'fileId' => $id]);
        Facade::policies()->create(['name' => 'Leave', 'fileId' => '/no/such/file.pdf']);
        Http::assertSentCount(3); // the token and the two creates, no uploads
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/org/policies') && ($r->data()['fileId'] ?? '') === $id);
    }

    public function test_files_can_be_uploaded_through_the_resource(): void
    {
        $this->assertTrue(method_exists(Facade::files(), 'upload'));
        $this->assertNotContains('upload', array_map(fn ($m) => $m->getName(), array_filter((new ReflectionClass(Facade::files()))->getMethods(), fn ($m) => $m->getAttributes(Endpoint::class) !== [])));
    }

    public function test_receipts_are_uploaded_as_receipts_for_an_expense_and_for_a_travel_claim(): void
    {
        $a = tempnam(sys_get_temp_dir(), 'ezhr');
        $b = tempnam(sys_get_temp_dir(), 'ezhr');
        file_put_contents($a, '%PDF-1.4 a');
        file_put_contents($b, '%PDF-1.4 b');
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/files' => Http::sequence()
                ->push(['fileId' => 'r-1', 'uploadUrl' => 'https://files.test/p/r-1'], 201)
                ->push(['fileId' => 'r-2', 'uploadUrl' => 'https://files.test/p/r-2'], 201)
                ->push(['fileId' => 'r-3', 'uploadUrl' => 'https://files.test/p/r-3'], 201),
            'files.test/*' => Http::response('', 200),
            'ezhr.test/v1/files/*/confirm' => Http::sequence()->push(['id' => 'r-1'])->push(['id' => 'r-2'])->push(['id' => 'r-3']),
            'ezhr.test/v1/companies/c1/expenses/records' => Http::response(['id' => 'e1'], 201),
            'ezhr.test/v1/companies/c1/travel-claims/records' => Http::response(['id' => 't1'], 201),
        ]);
        Facade::expenses()->record('c1', ['fileId' => $a, 'amountMinor' => 100]);
        Facade::travel()->claims()->record('c1', ['fileIds' => [$a, 'already-an-id', $b], 'tripId' => 't']);
        $kinds = [];
        $bodies = [];
        Http::assertSent(function (Request $r) use (&$kinds, &$bodies) {
            if (str_ends_with($r->url(), '/v1/files')) {
                $kinds[] = $r->data()['kind'];
            }
            if (str_ends_with($r->url(), '/records')) {
                $bodies[] = $r->data();
            }

            return true;
        });
        $this->assertSame(['receipt', 'receipt', 'receipt'], $kinds);
        $this->assertSame('r-1', $bodies[0]['fileId']);
        $this->assertSame(['r-2', 'already-an-id', 'r-3'], $bodies[1]['fileIds']);
        unlink($a);
        unlink($b);
    }
}
