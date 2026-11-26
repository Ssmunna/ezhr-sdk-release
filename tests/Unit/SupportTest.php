<?php

namespace EzHr\Laravel\Tests\Unit;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\EzHr;
use EzHr\Laravel\Facades\EzHr as Facade;
use EzHr\Laravel\Http\RequestOptions;
use EzHr\Laravel\Support\CursorPage;
use EzHr\Laravel\Support\Download;
use EzHr\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class SupportTest extends TestCase
{
    public function test_a_page_is_countable_iterable_and_knows_whether_more_follow(): void
    {
        $last = new CursorPage([['id' => 3]]);
        $this->assertFalse($last->hasMore());
        $this->assertNull($last->next());
        $this->assertNull($last->nextCursor());

        $first = new CursorPage([['id' => 1], ['id' => 2]], 'c2', fn (string $cursor) => $cursor === 'c2' ? $last : throw new \LogicException('wrong cursor'));
        $this->assertTrue($first->hasMore());
        $this->assertSame('c2', $first->nextCursor());
        $this->assertCount(2, $first);
        $this->assertSame([1, 2], array_column(iterator_to_array($first), 'id'));
        $this->assertSame($last, $first->next());
        $this->assertSame([1, 2, 3], array_column(iterator_to_array($first->all(), false), 'id'));
    }

    public function test_a_cursor_without_a_way_to_fetch_ends_the_walk(): void
    {
        $page = new CursorPage([['id' => 1]], 'c2');
        $this->assertFalse($page->hasMore());
        $this->assertSame([1], array_column(iterator_to_array($page->all(), false), 'id'));
    }

    /** @return array<string, array{string, ?string}> */
    public static function dispositions(): array
    {
        return [
            'quoted' => ['attachment; filename="payslip-2026-10.pdf"', 'payslip-2026-10.pdf'],
            'bare' => ['attachment; filename=export.csv', 'export.csv'],
            'utf8 star' => ["attachment; filename*=UTF-8''r%C3%A9sum%C3%A9.pdf", 'résumé.pdf'],
            'none' => ['inline', null],
        ];
    }

    #[DataProvider('dispositions')]
    public function test_the_file_name_is_read_from_content_disposition(string $header, ?string $expected): void
    {
        $this->assertSame($expected, Download::filenameFrom($header));
    }

    public function test_a_download_is_saved_to_a_file_or_into_a_folder_under_its_own_name(): void
    {
        $dir = sys_get_temp_dir().'/ezhr-dl-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $d = new Download('a,b', 'text/csv', '../evil/report.csv');

        $this->assertSame(3, $d->size());
        $into = $d->saveTo($dir);
        $this->assertSame($dir.'/report.csv', $into, 'only the base name is used');
        $this->assertSame('a,b', file_get_contents($into));
        $this->assertSame($dir.'/x.csv', $d->saveTo($dir.'/x.csv'));
        $this->assertSame($dir.'/download', (new Download('z', 'text/plain'))->saveTo($dir));

        $this->expectException(EzHrException::class);
        $d->saveTo($dir.'/missing/dir/x.csv');
    }

    public function test_request_options_build_without_touching_the_original(): void
    {
        $a = RequestOptions::idempotencyKey();
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $a->idempotencyKey);
        $this->assertSame('mine', RequestOptions::idempotencyKey('mine')->idempotencyKey);
        $this->assertSame('"v3"', RequestOptions::ifMatch('"v3"')->ifMatch);
        $b = $a->withTimeout(5);
        $this->assertSame(5, $b->timeout);
        $this->assertNull($a->timeout);
        $this->assertSame($a->idempotencyKey, $b->idempotencyKey);
    }

    public function test_the_provider_registers_one_client_the_facade_and_the_alias(): void
    {
        $this->assertSame($this->app->make(EzHr::class), $this->app->make('ezhr'));
        $this->assertSame($this->app->make(EzHr::class), $this->app->make(EzHr::class));
        $this->assertSame('ezhr', config('ezhr.cache_prefix'));
        $this->assertSame(Facade::getFacadeRoot(), $this->app->make(EzHr::class));
        $this->assertArrayHasKey('ezhr:test-connection', Artisan::all());
        $this->assertArrayHasKey('ezhr:install', Artisan::all());
    }

    public function test_the_user_agent_names_the_sdk_php_and_laravel(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->token()), 'ezhr.test/v1/org/plan' => Http::response(['id' => 'p'])]);
        Facade::organization()->plan();
        Http::assertSent(fn ($r) => str_contains($r->header('User-Agent')[0] ?? '', 'ezhr-laravel/') && str_contains($r->header('User-Agent')[0], 'php/'));
    }
}
