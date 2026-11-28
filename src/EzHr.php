<?php

namespace EzHr\Laravel;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Partner\Contexts;
use EzHr\Laravel\Partner\Webhooks;
use EzHr\Laravel\Support\FileUploader;

/**
 * The entry point: one accessor per part of EZ HR, for example $ezhr->employees()->list($companyId).
 * Use it through the EzHr facade, or inject EzHr\Laravel\EzHr.
 */
class EzHr
{
    /** @var array<string, object> */
    private array $resources = [];

    /**
     * @param  ?Contexts  $contexts  builds the partner, tenant and user clients (null when the client is made by hand)
     * @param  ?string  $tenant  the partner's id of the tenant this client acts in
     * @param  ?string  $user  the partner's id of the person this client acts as
     */
    public function __construct(
        private readonly Connector $connector,
        private readonly FileUploader $uploader,
        private readonly ?Contexts $contexts = null,
        private readonly ?string $tenant = null,
        private readonly ?string $user = null,
    ) {}

    // ---- partners: the SaaS that signs up its own tenants (see the README, "Partner") ------------------------------

    /**
     * The partner API: your tenants, the people linked to them and your webhook. Needs EZHR_PARTNER_KEY and EZHR_PARTNER_SECRET.
     */
    public function partner(): Resources\Partner
    {
        $c = $this->contexts();

        return $this->resource(Resources\Partner::class, fn () => new Resources\Partner($c->partnerConnector(), $c->partnerUploader()));
    }

    /**
     * The whole organization API of one of your tenants, as its Owner, for system work (sync jobs, admin tools).
     * Everything `EzHr::` offers works on it, except `me()`: use asUser() for a person's own work.
     */
    public function forTenant(string $tenant): self
    {
        return $this->contexts()->tenant($tenant);
    }

    /**
     * One person of the tenant: their own roles, scope and approvals apply, and `me()` is their own data. Call it on
     * `forTenant()`. The user id is the one you gave to `partner()->users()->link()`.
     */
    public function asUser(string $user): self
    {
        if ($this->tenant === null) {
            throw new EzHrException('Choose the tenant first: EzHr::forTenant($tenant)->asUser($user).');
        }

        return $this->contexts()->user($this->tenant, $user);
    }

    /**
     * The signed-in person's own part of EZ HR: leave, payslips, attendance, expenses and the rest of the employee
     * self-service. Only for a client made with asUser().
     */
    public function me(): Resources\Me
    {
        if ($this->user === null) {
            throw new EzHrException('me() is a person\'s own data. Use EzHr::forTenant($tenant)->asUser($user)->me(), or the organization methods for system work.');
        }

        return $this->resource(Resources\Me::class, fn () => new Resources\Me($this->connector, $this->uploader));
    }

    /** Checks that a webhook came from EZ HR and reads it: EzHr::webhooks()->verify($request). */
    public function webhooks(): Webhooks
    {
        return new Webhooks($this->contexts()->settings());
    }

    private function contexts(): Contexts
    {
        return $this->contexts ?? throw new EzHrException('Partner features are not set up on this client. Resolve it from the container: app(EzHr::class).');
    }

    /** The HTTP layer, for the status, ETag and request id of the latest answer: ->connector()->lastResponse(). */
    public function connector(): Connector
    {
        return $this->connector;
    }

    // <generated:accessors>
    public function announcements(): Resources\Announcements
    {
        return $this->resource(Resources\Announcements::class, fn () => new Resources\Announcements($this->connector, $this->uploader));
    }

    public function approvals(): Resources\Approvals
    {
        return $this->resource(Resources\Approvals::class, fn () => new Resources\Approvals($this->connector, $this->uploader));
    }

    public function assets(): Resources\Assets
    {
        return $this->resource(Resources\Assets::class, fn () => new Resources\Assets($this->connector, $this->uploader));
    }

    public function attendance(): Resources\Attendance
    {
        return $this->resource(Resources\Attendance::class, fn () => new Resources\Attendance($this->connector, $this->uploader));
    }

    public function audit(): Resources\Audit
    {
        return $this->resource(Resources\Audit::class, fn () => new Resources\Audit($this->connector, $this->uploader));
    }

    public function celebrations(): Resources\Celebrations
    {
        return $this->resource(Resources\Celebrations::class, fn () => new Resources\Celebrations($this->connector, $this->uploader));
    }

    public function companies(): Resources\Companies
    {
        return $this->resource(Resources\Companies::class, fn () => new Resources\Companies($this->connector, $this->uploader));
    }

    public function employees(): Resources\Employees
    {
        return $this->resource(Resources\Employees::class, fn () => new Resources\Employees($this->connector, $this->uploader));
    }

    public function esign(): Resources\Esign
    {
        return $this->resource(Resources\Esign::class, fn () => new Resources\Esign($this->connector, $this->uploader));
    }

    public function expenses(): Resources\Expenses
    {
        return $this->resource(Resources\Expenses::class, fn () => new Resources\Expenses($this->connector, $this->uploader));
    }

    public function files(): Resources\Files
    {
        return $this->resource(Resources\Files::class, fn () => new Resources\Files($this->connector, $this->uploader));
    }

    public function helpdesk(): Resources\Helpdesk
    {
        return $this->resource(Resources\Helpdesk::class, fn () => new Resources\Helpdesk($this->connector, $this->uploader));
    }

    public function holidays(): Resources\Holidays
    {
        return $this->resource(Resources\Holidays::class, fn () => new Resources\Holidays($this->connector, $this->uploader));
    }

    public function imports(): Resources\Imports
    {
        return $this->resource(Resources\Imports::class, fn () => new Resources\Imports($this->connector, $this->uploader));
    }

    public function leave(): Resources\Leave
    {
        return $this->resource(Resources\Leave::class, fn () => new Resources\Leave($this->connector, $this->uploader));
    }

    public function organization(): Resources\Organization
    {
        return $this->resource(Resources\Organization::class, fn () => new Resources\Organization($this->connector, $this->uploader));
    }

    public function payroll(): Resources\Payroll
    {
        return $this->resource(Resources\Payroll::class, fn () => new Resources\Payroll($this->connector, $this->uploader));
    }

    public function performance(): Resources\Performance
    {
        return $this->resource(Resources\Performance::class, fn () => new Resources\Performance($this->connector, $this->uploader));
    }

    public function policies(): Resources\Policies
    {
        return $this->resource(Resources\Policies::class, fn () => new Resources\Policies($this->connector, $this->uploader));
    }

    public function privacy(): Resources\Privacy
    {
        return $this->resource(Resources\Privacy::class, fn () => new Resources\Privacy($this->connector, $this->uploader));
    }

    public function recruitment(): Resources\Recruitment
    {
        return $this->resource(Resources\Recruitment::class, fn () => new Resources\Recruitment($this->connector, $this->uploader));
    }

    public function reports(): Resources\Reports
    {
        return $this->resource(Resources\Reports::class, fn () => new Resources\Reports($this->connector, $this->uploader));
    }

    public function roles(): Resources\Roles
    {
        return $this->resource(Resources\Roles::class, fn () => new Resources\Roles($this->connector, $this->uploader));
    }

    public function security(): Resources\Security
    {
        return $this->resource(Resources\Security::class, fn () => new Resources\Security($this->connector, $this->uploader));
    }

    public function supportTickets(): Resources\SupportTickets
    {
        return $this->resource(Resources\SupportTickets::class, fn () => new Resources\SupportTickets($this->connector, $this->uploader));
    }

    public function training(): Resources\Training
    {
        return $this->resource(Resources\Training::class, fn () => new Resources\Training($this->connector, $this->uploader));
    }

    public function travel(): Resources\Travel
    {
        return $this->resource(Resources\Travel::class, fn () => new Resources\Travel($this->connector, $this->uploader));
    }

    public function users(): Resources\Users
    {
        return $this->resource(Resources\Users::class, fn () => new Resources\Users($this->connector, $this->uploader));
    }
    // </generated:accessors>

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  callable(): T  $make
     * @return T
     */
    private function resource(string $class, callable $make): object
    {
        /** @var T */
        return $this->resources[$class] ??= $make();
    }
}
