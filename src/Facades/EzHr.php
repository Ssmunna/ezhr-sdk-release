<?php

namespace EzHr\Laravel\Facades;

use EzHr\Laravel\Testing\EzHrFake;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \EzHr\Laravel\Http\Connector connector()
 * @method static \EzHr\Laravel\Resources\Partner partner()
 * @method static \EzHr\Laravel\EzHr forTenant(string $tenant)
 * @method static \EzHr\Laravel\EzHr asUser(string $user)
 * @method static \EzHr\Laravel\Resources\Me me()
 * @method static \EzHr\Laravel\Partner\Webhooks webhooks()
 *                                                          <generated:methods>
 * @method static \EzHr\Laravel\Resources\Announcements announcements()
 * @method static \EzHr\Laravel\Resources\Audit audit()
 * @method static \EzHr\Laravel\Resources\Celebrations celebrations()
 * @method static \EzHr\Laravel\Resources\Companies companies()
 * @method static \EzHr\Laravel\Resources\Employees employees()
 * @method static \EzHr\Laravel\Resources\Esign esign()
 * @method static \EzHr\Laravel\Resources\Files files()
 * @method static \EzHr\Laravel\Resources\Holidays holidays()
 * @method static \EzHr\Laravel\Resources\Imports imports()
 * @method static \EzHr\Laravel\Resources\Organization organization()
 * @method static \EzHr\Laravel\Resources\Policies policies()
 * @method static \EzHr\Laravel\Resources\Privacy privacy()
 * @method static \EzHr\Laravel\Resources\Roles roles()
 * @method static \EzHr\Laravel\Resources\Security security()
 * @method static \EzHr\Laravel\Resources\SupportTickets supportTickets()
 * @method static \EzHr\Laravel\Resources\Users users()
 *                                                      </generated:methods>
 *
 * @see \EzHr\Laravel\EzHr
 */
class EzHr extends Facade
{
    /**
     * Answer every EZ HR call from an array instead of the network; see EzHrFake for the format.
     *
     * @param  array<string, mixed>  $responses  "METHOD /path/{param}" => array | closure | Http::response()
     */
    public static function fake(array $responses = []): void
    {
        EzHrFake::install(static::$app ?? Container::getInstance(), $responses);
    }

    /** @param  string|callable(Request): bool  $match */
    public static function assertSent(string|callable $match, ?int $times = null): void
    {
        EzHrFake::assertSent($match, $times);
    }

    /** @param  string|callable(Request): bool  $match */
    public static function assertNotSent(string|callable $match): void
    {
        EzHrFake::assertNotSent($match);
    }

    public static function assertNothingSent(): void
    {
        EzHrFake::assertNothingSent();
    }

    public static function assertSentCount(int $count): void
    {
        EzHrFake::assertSentCount($count);
    }

    protected static function getFacadeAccessor(): string
    {
        return \EzHr\Laravel\EzHr::class;
    }
}
