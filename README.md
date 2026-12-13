# EZ HR for Laravel

Run your EZ HR organization from your own Laravel app. People, leave, attendance, payroll, expenses, travel, assets,
helpdesk, recruitment, performance, training, reports and more: **280 methods, one for every organization-level
operation** of the EZ HR web app (and, for a SaaS with many tenants, the employee self-service and partner methods: [Partners](#partners-a-saas-with-many-tenants)). The SDK goes through the same backend and the same rules as the dashboard, so
validation, approvals, limits and the audit trail all behave the same.

```php
use EzHr\Laravel\Facades\EzHr;

$employees = EzHr::employees()->list($companyId);
$run = EzHr::payroll()->runs()->create($companyId, ['month' => '2026-11']);
$run = EzHr::payroll()->runs()->waitUntil($run['id']);   // the calculation runs in the background
```

**Contents:** [Quick start](#quick-start) · [How it works](#how-it-works) · [Rules you should know](#rules-you-should-know) ·
[What is in the SDK](#what-is-in-the-sdk) · [Using it](#using-it) · [Recipes](#recipes) · [Partners](#partners-a-saas-with-many-tenants) · [Errors](#errors) ·
[Troubleshooting](#troubleshooting) · [Testing](#testing-your-code) · [Configuration](#configuration) ·
[Method reference](docs/REFERENCE.md)

- PHP 8.2 or newer. Laravel 10, 11, 12 or 13.
- Not covered on purpose: the employee self-service area (`/me`), sign-in, Platform Admin and key management. A key acts
  as the organization, not as a person. See [What a key cannot do](#what-a-key-cannot-do).

## Quick start

Five steps, about five minutes.

### 1. Install

The package is installed straight from its GitHub repository (it is not on Packagist). Add the repository to your app's
`composer.json` once:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/Ssmunna/ezhr-sdk-release" }
]
```

```bash
composer require ezhr/laravel-sdk
php artisan ezhr:install
```

`ezhr:install` publishes `config/ezhr.php` and prints the three `.env` lines you need. Later, `composer update
ezhr/laravel-sdk` picks up every new release that fits your version constraint.

> Composer reads GitHub through its API, and anonymous use has a low rate limit. On a CI server, give Composer a
> read-only token once: `composer config -g github-oauth.github.com <token>`. Without one it falls back to `git clone`,
> which is slower but works.

### 2. Open the SDK page

The SDK is **on for every organization**: nobody has to switch it on. In the Organization panel open **SDK**. If you can
see the module (the permission `org.sdk.manage`, which the Owner has), you can create keys. In the rare case that EZ HR has
turned it off for an organization, the page says so and has a button that asks support to turn it on again.

### 3. Create a key

On the **SDK** page press **Create key** and fill in:

| Field | What to put |
| --- | --- |
| **Name** | Anything that tells you which app it is: `Payroll sync`, `HR portal`. It shows in the audit log. |
| **Domain** | The host of your Laravel app's `APP_URL`, for example `app.example.com`. A wildcard is allowed: `*.example.com`. |
| **IP allow-list** (optional) | The public IP addresses or CIDR ranges your server calls from, for example `203.0.113.10` or `203.0.113.0/24`. Empty means any IP. |

Copy the **client key** (`ezk_...`) and the **secret key** (`ezs_...`). **The secret is shown once.** If you lose it,
use **Regenerate** to get a new one.

You can have up to **10 active keys**: use one key per app or per environment so that you can revoke one without
touching the others.

### 4. Put the keys in `.env`

```dotenv
EZHR_BASE_URL=https://your-ezhr-address
EZHR_CLIENT_KEY=ezk_...
EZHR_SECRET_KEY=ezs_...
```

- `EZHR_BASE_URL` is the address of your EZ HR server, for example `https://ezhr.69-62-75-146.nip.io`. No trailing slash
  and no `/v1`: the package adds the paths itself.
- Your Laravel app's `APP_URL` host must match the **Domain** you gave the key, or you set `EZHR_APP_HOST` to that host.
  On a local machine with `APP_URL=http://localhost:8000`, create the key with the domain `localhost`.
- After you change `.env`, run `php artisan config:clear` (a cached config keeps the old values).

### 5. Test the connection

```bash
php artisan ezhr:test-connection
```

```
 INFO  Connected.

 Organization .......... Acme Group (acme)
 Key ................... Payroll sync · app.example.com
 Permissions ........... 43
```

If it says anything else, see [Troubleshooting](#troubleshooting). Then start using it:

```php
use EzHr\Laravel\Facades\EzHr;

$companies = EzHr::companies()->list();
```

## How it works

```
Your Laravel app ──(client key + secret)──▶ EZ HR  POST /v1/sdk/token
                 ◀──── 15-minute token ─────
Your Laravel app ──(token)────────────────▶ EZ HR  any organization operation
```

1. **The key identifies your organization.** The client key contains the organization and the key, so there is no
   company code to send. A wrong key, a wrong secret, a revoked key or a key of another organization gets no access
   at all.
2. **The package swaps the key pair for a short-lived token** (15 minutes) and keeps it in your Laravel cache. It renews
   it before it ends and whenever EZ HR says it is no longer valid. Many queue workers share one token, and you never
   handle tokens yourself.
3. **Every call is checked on EZ HR's side**: the SDK is enabled for your organization, the key is active, your server's
   IP is on the allow-list (if you set one), the domain matches, and the key has the permission. EZ HR's own business
   rules then apply as in the dashboard.
4. **A key is a hidden service user with the Owner role.** It can do everything the organization's Owner can do. It is
   not listed among your people, receives no notifications and cannot sign in. What it does is written in the audit log
   as `SDK · <key name>`.
5. **When you regenerate a key, the old secret and every token made with it stop at once.** Revoking a key, or Platform
   Admin switching the SDK off, also stops it at once.

## Rules you should know

### Security

- **Server side only.** Never put the secret in browser code, a mobile app or a public repository.
- **Set an IP allow-list.** The domain is sent by your app and can be faked by anyone who has the key; an IP cannot.
  Behind a load balancer or proxy, EZ HR must be told to trust the proxy (`TRUSTED_PROXIES`), otherwise it sees the
  proxy's IP. Ask whoever runs EZ HR.
- **Treat the secret like a database password.** If it leaks: **Regenerate** (or **Revoke**) on the SDK page.
- **One key per app and environment.** Staging and production should never share a key.

### What a key cannot do

| Not available | Why |
| --- | --- |
| `/v1/me/*` (my leave, my payslips, my profile) | A key is the organization, not a person. Use the HR methods instead, for example `leave()->record()` for an employee. A SaaS partner reaches `/me` as a person: see [Partners](#partners-a-saas-with-many-tenants). |
| Sign in, passwords, 2FA | The SDK has its own token exchange. |
| Managing SDK keys | A key cannot create, regenerate or revoke keys. Do that on the SDK page. |
| Platform Admin | Not part of an organization. |

Calling one of these gives a `ForbiddenException` with the code `sdk_route_not_allowed`.

### Things EZ HR decides for you

The SDK sends what you give it and returns what EZ HR answers. EZ HR keeps all its own rules, so these are normal
answers and not SDK bugs:

- **Plan limits.** For example, a plan allows a number of companies; going over gives a `ConflictException`.
- **Approvals.** Payroll, leave, expenses and trips follow the organization's approval workflows. A request is never
  approved by the person who made it: **a pay run or a request that the key submits must be approved by a person** in
  the dashboard. The key can decide requests that other people made, because it holds the permission to decide.
- **Email-based actions need the organization's SMTP settings.** Inviting a person, and asking for an e-sign signature
  (which needs an invited person), answer `email_not_configured` until SMTP is set up (`security()->email()->save(...)`).
- **Actions that belong to the person themselves** are not available to a key: recording one's own training progress,
  or giving performance feedback as an employee (a key has no employee record).
- **Records that are used cannot be deleted**: a pushed policy keeps its acknowledgement record; a company with people
  cannot be archived; the default shift cannot be removed. You get a `ConflictException` that says why.
- **Background work.** Payroll calculation, payslip and bank-file generation, and employee imports run in EZ HR's
  worker. Start them, then wait or poll (see [Recipes](#recipes)).
- **Rate limit:** 300 requests a minute for each token.

## What is in the SDK

Every part of EZ HR is an accessor on the `EzHr` facade; some have children (for example
`EzHr::payroll()->runs()`). The full list of all 359 methods (280 organization, 58 self-service, 21 partner), with the request each one sends, its body fields, query
parameters and what it returns, is in the **[method reference](docs/REFERENCE.md)**.

| Accessor | What it does | Methods |
| --- | --- | ---: |
| `organization()` | Plan and usage, diversity, group people directory, global search, permission catalog | 5 |
| `companies()` | Companies, `grades()`, `departments()`, `locations()`, org chart | 18 |
| `employees()` | People of a company and everything on a profile: `bank()`, `compensation()`, `documents()`, emergency contacts, timeline, exit, reactivate, invite | 17 |
| `users()`, `roles()` | The organization's sign-in users and role permissions | 4 · 5 |
| `security()` | Security settings (2FA, sessions, IP list) and the organization's SMTP `email()` settings | 6 |
| `audit()`, `privacy()` | Audit log, privacy (export and erasure) requests | 1 · 3 |
| `files()`, `imports()` | File upload and download links, bulk employee import | 3 · 6 |
| `policies()`, `esign()` | Policies and acknowledgements, e-signature requests | 7 · 3 |
| `announcements()`, `holidays()`, `celebrations()` | Company news, holiday calendars, birthdays and anniversaries | 4 · 4 · 1 |
| `supportTickets()` | Tickets to EZ HR support | 4 |
| `approvals()` | The approval inbox, decisions, and `workflows()` per company | 7 |
| `leave()` | `types()`, `settings()`, `requests()`, record leave, balances, adjustments | 12 |
| `attendance()` | `shifts()`, `rota()`, daily board, register, records, fixes, geofence rules, remote areas, check-in reviews | 20 |
| `payroll()` | `settings()`, `runs()` (calculate, submit, finalize, payslips), `adjustments()`, `exports()`, `profile()` | 25 |
| `expenses()` | Claims, `categories()`, `settings()`, summary | 11 |
| `travel()` | `trips()`, `claims()`, `zones()`, `daRates()`, `settings()`, live map | 23 |
| `assets()` | Inventory, assign and return, retire | 9 |
| `helpdesk()` | `tickets()`, `categories()`, agents, summary, letters | 14 |
| `recruitment()` | `jobs()`, `candidates()`, `offers()`, summary | 15 |
| `performance()` | `cycles()`, `reviews()`, `goals()`, `feedback()` | 15 |
| `training()` | `courses()`, enrollments, progress, summary | 11 |
| `reports()` | Report library, export, `scheduled()` reports | 8 |

Method names follow the dashboard: `list`, `get`, `create`, `update`, `delete` for plain records, and the action's own
verb for actions (`submit`, `finalize`, `assign`, `return`, `cancel`, `push`, `publish`).

## Using it

### The shape of a call

```php
EzHr::accessor()->child()->method(string ...$pathParams, array $bodyOrQuery = [], ?RequestOptions $options = null)
```

- **Path parameters first**, as strings, in the order they appear in the URL: a company id, then a record id.
- **Then your data**: `array $body` for create/update/action methods, `array $query` for reads and deletes.
- Methods return what EZ HR answers, as an array. IDs are UUID strings.
- **Fields marked `*` or "required"** in the [method reference](docs/REFERENCE.md) must be present. Field names are
  camelCase, amounts are in minor units (`4500` = 45.00), dates are `YYYY-MM-DD`.
- Update methods (`PUT`) replace the record: send the whole body, not only the changed field. The reference tells you
  which fields are required.

```php
$company = EzHr::companies()->create([
    'legalName' => 'Acme Trading LLC', 'country' => 'AE', 'currency' => 'AED',
    'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1,
]);
$cid = $company['id'];

EzHr::companies()->departments()->create($cid, ['name' => 'Finance']);

$employee = EzHr::employees()->create($cid, [
    'firstName' => 'Sara', 'lastName' => 'Khan', 'workEmail' => 'sara@acme.test', 'joinedOn' => '2026-01-05',
]);

EzHr::leave()->record($cid, [
    'employeeId' => $employee['id'], 'typeId' => $typeId, 'startOn' => '2026-12-14', 'endOn' => '2026-12-15',
]);
```

The same methods are available without the facade: inject `EzHr\Laravel\EzHr` into a controller or job.

### Pages

Long lists are paged. A page is iterable and countable; `all()` walks every page, fetching the next one only when you
reach it:

```php
$page = EzHr::employees()->list($cid, ['status' => 'active', 'limit' => 50]);
$page->items();        // this page
$page->nextCursor();   // null on the last page

foreach (EzHr::employees()->list($cid, ['status' => 'active'])->all() as $employee) {
    // every active employee, page after page
}
```

### Files

`EzHr::files()->upload($path)` uploads a file and returns it. Wherever EZ HR wants a `fileId`, you can pass a local file
path, an `SplFileInfo` or an `UploadedFile` instead, and the SDK uploads it first:

```php
EzHr::employees()->documents()->add($employeeId, [
    'kind' => 'Contract', 'name' => 'Employment contract', 'fileId' => storage_path('app/contract.pdf'),
]);
EzHr::expenses()->record($cid, [/* ... */ 'fileId' => $request->file('receipt')]);
```

Methods that return a file (report exports, the import template) give a `Download`:

```php
$csv = EzHr::reports()->export($cid, 'headcount', ['format' => 'csv']);
$csv->body;                          // the bytes
$csv->contentType;                   // text/csv
$csv->saveTo(storage_path('app'));   // saves it under the name EZ HR gave it, returns the path
```

### Payroll runs

A pay run is calculated in the background. `waitUntil()` polls until it reaches a status and throws if the calculation
fails:

```php
$run = EzHr::payroll()->runs()->create($cid, ['month' => '2026-11']);
$run = EzHr::payroll()->runs()->waitUntil($run['id'], ['review'], timeout: 120);
```

### Retries and idempotency

`GET`, `PUT` and `DELETE` are retried (twice, with a pause that grows) after a connection error, 429, 502, 503 or 504,
and `Retry-After` is respected. A `POST` is retried **only** when it carries an idempotency key, which EZ HR honours, so
a retry never does the same thing twice:

```php
use EzHr\Laravel\Http\RequestOptions;

EzHr::attendance()->setRecord($cid, $body, RequestOptions::idempotencyKey('payroll-sync-2026-11-14'));
```

`RequestOptions::idempotencyKey()` without an argument makes a random key. `RequestOptions::ifMatch($etag)` sends
`If-Match`; `->withTimeout(5)` sets a timeout for one call. The latest answer's ETag and request id are in
`EzHr::connector()->lastResponse()`. Change the number of retries with `EZHR_RETRIES`.

## Recipes

### Onboard a new hire

```php
$employee = EzHr::employees()->create($cid, [
    'firstName' => 'Omar', 'lastName' => 'Saleh', 'workEmail' => 'omar@acme.test', 'joinedOn' => '2026-03-01',
]);
$id = $employee['id'];

EzHr::employees()->compensation()->set($id, [
    'effectiveFrom' => '2026-03-01', 'currency' => 'AED', 'components' => ['basic' => 800000, 'housing' => 200000],
]);
EzHr::employees()->bank()->set($id, [
    'bankName' => 'Emirates NBD', 'holderName' => 'Omar Saleh', 'accountNumber' => 'AE070331234567890123456', 'currency' => 'AED',
]);
EzHr::employees()->documents()->add($id, ['kind' => 'Contract', 'name' => 'Contract', 'fileId' => storage_path('app/omar.pdf')]);
```

### Import many employees from a CSV

```php
$template = EzHr::imports()->template();             // a Download with the right columns
$import = EzHr::imports()->create($cid, ['fileId' => storage_path('app/people.csv')]);
EzHr::imports()->validate($import['id'], ['mapping' => ['First name' => 'firstName', 'Last name' => 'lastName', 'Email' => 'workEmail', 'Joined' => 'joinedOn']]);
EzHr::imports()->commit($import['id']);              // runs in the background
// poll EzHr::imports()->get($import['id'])['status'] until it is 'done'
```

`validate` answers how many rows are ready and lists each row that needs attention; rows with problems are skipped on
commit and returned in a CSV (`skippedFileId`).

### Run payroll for a month

```php
$run = EzHr::payroll()->runs()->create($cid, ['month' => '2026-11']);
$run = EzHr::payroll()->runs()->waitUntil($run['id'], ['review']);

foreach (EzHr::payroll()->runs()->items($run['id'])['data'] as $item) {
    foreach ($item['flags'] as $flag) {
        if ($flag['level'] === 'review') {            // flags that need a written reason before approval
            EzHr::payroll()->runs()->acknowledgeFlag($run['id'], [
                'employeeId' => $item['employeeId'], 'code' => $flag['code'], 'reason' => 'Checked with the employee',
            ]);
        }
    }
}

EzHr::payroll()->runs()->submit($run['id']);          // now a person approves it in the dashboard (or via approvals)
// after approval:
EzHr::payroll()->runs()->finalize($run['id']);
// the worker then builds payslips and the bank file; when outputsStatus is 'ready':
EzHr::payroll()->runs()->publishPayslips($run['id']);
```

### Record leave and attendance

```php
EzHr::leave()->record($cid, ['employeeId' => $eid, 'typeId' => $typeId, 'startOn' => '2026-12-14', 'endOn' => '2026-12-15', 'reason' => 'Rest']);
EzHr::leave()->adjustBalance($eid, ['typeId' => $typeId, 'days' => 3, 'note' => 'Carry over']);

EzHr::attendance()->setRecord($cid, ['employeeId' => $eid, 'day' => '2026-11-10', 'checkIn' => '09:00', 'checkOut' => '18:00']);
EzHr::attendance()->rota()->apply($cid, ['employeeIds' => [$eid], 'from' => '2026-12-01', 'to' => '2026-12-07', 'pattern' => [$shiftId]]);
```

### Export a report on a schedule

```php
$report = EzHr::reports()->export($cid, 'headcount', ['format' => 'xlsx']);
$report->saveTo(storage_path('app/reports'));

EzHr::reports()->scheduled()->create($cid, [
    'reportKey' => 'headcount', 'frequency' => 'weekly', 'weekday' => 1, 'atTime' => '08:00',
    'format' => 'csv', 'recipients' => ['hr@acme.test'],
]);
```

The same reports added up over all companies of the organization (the Reports page of the Organization panel):

```php
$all = EzHr::reports()->group()->list();                       // 8 reports, each with a `companies` table
$pay = EzHr::reports()->group()->get('payroll_cost');          // one block per currency in `currencies`, never added together
EzHr::reports()->group()->export('attendance_rate', ['format' => 'pdf'])->saveTo(storage_path('app/reports'));

EzHr::reports()->groupScheduled()->create([
    'reportKey' => 'headcount', 'frequency' => 'monthly', 'monthDay' => 1, 'atTime' => '08:00',
    'timezone' => 'Asia/Dhaka', 'format' => 'xlsx', 'recipients' => ['ceo@acme.test'],
]);
```

### Read the audit log

```php
foreach (EzHr::audit()->list(['limit' => 100])->all() as $entry) {
    // $entry['actorName'] is "SDK · Payroll sync" for everything done through a key
}
```

### Use it from a queued job

```php
class SyncPeople implements ShouldQueue
{
    public function handle(): void
    {
        foreach (EzHr::employees()->list($this->companyId, ['status' => 'active'])->all() as $employee) {
            // ...
        }
    }
}
```

Workers share the cached token, so a hundred jobs do not make a hundred token requests.

## Partners: a SaaS with many tenants

This is for a **SaaS application whose own customers (tenants) each get their own EZ HR organization**, and whose people
(HR admins, managers, employees) use only the SaaS: they never see an EZ HR login page. A partner has **one key, made
once by EZ HR**. There is no key to create per tenant and nobody to switch the SDK on.

| In your SaaS | In EZ HR |
| --- | --- |
| The partner (your app) | A partner, with one key and secret |
| A tenant | An **organization**, with its own database |
| A store or branch of a tenant | A **company** of that organization |
| A person who signs in to your app | A **managed user** (no password, cannot sign in to EZ HR) |

Everything above [Using it](#using-it) still applies: the same 280 methods, the same rules. A partner only adds how
you sign in and **who is acting**.

### Get the partner key

EZ HR Platform Admin makes your partner (name, tenant limit, plan) and a key. A partner key **needs an IP allow-list**:
it reaches every one of your tenants, so it only works from your servers. The secret is shown once.

```dotenv
EZHR_BASE_URL=https://your-ezhr-address
EZHR_PARTNER_KEY=ezp_...
EZHR_PARTNER_SECRET=ezps_...
EZHR_WEBHOOK_SECRET=whsec_...    # see "Webhooks"
```

A partner holds up to two active keys, so you can rotate a secret without downtime: add the new key, deploy it, then
revoke the old one.

### Three ways to act

```php
use EzHr\Laravel\Facades\EzHr;

EzHr::partner()->tenants()->list();                 // 1. as the partner: create and manage tenants
EzHr::forTenant('T-42')->employees()->list($cid);   // 2. as one tenant (its Owner): system work, the 280 methods
EzHr::forTenant('T-42')->asUser('u-9')->me()->leave()->apply([...]);  // 3. as one person: their own roles, and /me
```

The ids (`T-42`, `u-9`) are **your own ids**. EZ HR remembers them, so you never store EZ HR ids unless you want to.
Tokens (15 minutes) are asked for, cached and renewed for you, one per tenant and one per person, and shared by all
your queue workers.

### Sign a tenant up

```php
$tenant = EzHr::partner()->tenants()->create([
    'externalId' => 'T-42',            // your id: the same id again returns the same tenant, never a second one
    'name' => 'Acme Trading',
    'country' => 'AE',
    'store' => [                       // the first store becomes the first company
        'externalId' => 'S-1', 'legalName' => 'Acme Trading LLC', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1,
    ],
]);                                    // answers at once with status "provisioning"
```

The organization is built in the background (a few seconds). Wait for it, or take the `tenant.ready` webhook:

```php
$tenant = EzHr::partner()->tenants()->get('T-42');   // status: provisioning | active | failed | suspended | deleting
```

A failed creation says why (`error`) and `EzHr::partner()->tenants()->retry('T-42')` tries again. A tenant has **no human
owner** and no email is sent: it is yours to run. `suspend`, `resume` and `delete` (a waiting period, then the database
is destroyed) are on the same resource. Your tenant limit and plan come from EZ HR; going over gives a `partner_quota`
conflict.

### Add a store

A store is a company of the tenant's organization. Your own id is the idempotency key again:

```php
$store = EzHr::partner()->stores()->create('T-42', [
    'externalId' => 'S-2', 'legalName' => 'Acme Marina LLC', 'currency' => 'AED', 'timezone' => 'Asia/Dubai', 'fyStartMonth' => 1,
    'copyFrom' => 'S-1',     // optional: take the setup of another store
]);

EzHr::partner()->stores()->list('T-42');            // the stores of the tenant
EzHr::partner()->stores()->close('T-42', 'S-2');    // frees its place in the plan
```

`copyFrom` gives the new store the **setup** of the other one so you do not repeat it for every branch: leave types and
weekend days, shifts, approval workflows, expense and ticket categories and settings, travel zones, rates and settings,
payroll settings, this year's whole-company holidays and departments. It copies no people, balances, records, files or
locations, and the two stores are independent afterwards. The store's `id` is the company id that the other methods take:
`EzHr::forTenant('T-42')->employees()->create($store['id'], [...])`.

The tenant's plan limits its companies (`plan_limit_reached`). A store with active people cannot be closed: exit them
first. EZ HR does not move an employee from one store to another, and a manager can manage people of another store.

### Link your people

Every employee you create in a tenant already has a managed user, so approvals and notifications can reach a manager
even before they have ever signed in to your app. Link your own user id to it:

```php
$employee = EzHr::forTenant('T-42')->employees()->create($cid, [...]);

EzHr::partner()->users()->link('T-42', 'u-9', [
    'employeeId' => $employee['id'],
    'roleKeys' => ['line_manager', 'employee'],   // EZ HR enforces exactly these roles on this person
    'companyIds' => [$cid],                       // the stores they apply to
]);
```

A person with no employee record, such as an HR admin of your SaaS, needs a `name` and `roleKeys` instead of
`employeeId`. `unlink` ends their access at once (their live tokens stop on the next request) and linking again brings
it back. An employee who has a normal EZ HR sign-in account cannot be linked (`employee_has_account`).

### Act as a person

When someone signs in to **your** app, you have authenticated them. Ask EZ HR to act as them:

```php
$me = EzHr::forTenant('T-42')->asUser($user->ezhr_id);   // the id you linked

$me->me()->leave()->balances();
$me->me()->leave()->apply(['typeId' => $typeId, 'startOn' => '2026-12-14', 'endOn' => '2026-12-14', 'reason' => 'Rest']);
$me->me()->payslips()->list();
$me->me()->attendance()->checkIn(['lat' => 25.2, 'lng' => 55.27]);

$me->approvals()->list();               // a manager's inbox: the same organization methods, with their permissions
$me->approvals()->decide($id, ['decision' => 'approve']);
```

This is the point of acting as a person instead of as the tenant: **EZ HR applies that person's own roles, company scope
and approval rules.** An employee's leave request waits for their manager; an employee cannot see another person's pay or
approve their own request; the audit log reads "Sara · via the app". You do not re-implement permissions in your SaaS.
`me()` exists only on a person's client; `forTenant()` alone has no `me()`.

A person cannot sign in, change a password, set up 2FA, list sessions or register a push device through the SDK (they have
none): those routes answer `sdk_route_not_allowed`.

### Webhooks

Your people never open EZ HR, so EZ HR calls **you**: a request is waiting for a manager, a decision was made, a payslip
is out, a tenant is ready. Set an `https` address once (the signing secret is shown the first time):

```php
EzHr::partner()->webhook()->set(['url' => 'https://app.example.com/hooks/ezhr']);   // returns "secret": "whsec_..." once
EzHr::partner()->webhook()->test();        // sends a ping and tells you what your server answered
EzHr::partner()->webhook()->deliveries();  // the latest attempts: status, error, milliseconds
```

Verify every delivery before you trust it, then use the event:

```php
Route::post('/hooks/ezhr', function (Request $request) {
    $event = EzHr::webhooks()->verify($request);       // throws InvalidWebhookException when it is not genuine

    if ($event->type === 'notification.created') {
        // $event->userExternalId() is YOUR user id; $event->data has the title, body and link
        Notification::sendNow(User::find($event->userExternalId()), ...);
    }

    return response()->noContent();                    // any 2xx means "received"
});
```

Events: `tenant.ready`, `tenant.failed`, `tenant.suspended`, `tenant.resumed`, `employee.created`, `employee.exited` and
`notification.created` (one per notified person: approvals pending, leave and expense decisions, e-sign requests,
announcements and everything else EZ HR would notify). Delivery is **at least once and in no promised order**: use the event
`id` to ignore repeats. A delivery your server does not answer with 2xx is tried again (30 seconds growing to 1 hour) for 24
hours; after that it waits for `EzHr::partner()->webhook()->retryDead()`. The address must be public: EZ HR will not call a
private or local address.

### What stays the same

- EZ HR does not change for partners: the same rules, limits (a tenant's plan limits its companies and people), approvals
  and audit. Moving an employee between stores is not possible, and a manager may manage people of another store.
- Everything is on your servers: keep the partner secret like a database password, and lock the key to your IPs.

### Testing a partner app

```php
EzHr::fake([
    'POST /v1/partner/tenants' => ['id' => 'o1', 'externalId' => 'T-42', 'status' => 'provisioning'],
    'GET /v1/me/leave/balances' => ['types' => [['name' => 'Annual']]],
]);
EzHr::forTenant('T-42')->asUser('u-9')->me()->leave()->balances();   // no server, no token requests
EzHr::assertSent('GET /v1/me/leave/balances');

// your webhook route: a correctly signed delivery
[$body, $headers] = \EzHr\Laravel\Partner\Webhooks::sign(['type' => 'notification.created', 'data' => ['userExternalId' => 'u-9']], 'whsec_fake');
```

## Errors

Everything the package throws extends `EzHr\Laravel\Exceptions\EzHrException`. It has `status()` (HTTP status),
`errorCode()` (for example `validation_failed`), `fields()` (field => message) and `requestId()` (quote it to support).

| Exception | When |
| --- | --- |
| `AuthenticationException` | The key or secret is wrong, revoked or regenerated. Check `.env`. |
| `SdkDisabledException` | EZ HR has turned the SDK off for your organization (it is on by default). |
| `ForbiddenException` | Refused: IP not allowed (`sdk_ip_not_allowed`), domain mismatch (`sdk_domain_mismatch`), a route a key cannot use (`sdk_route_not_allowed`), or a missing permission. |
| `NotFoundException` | The record does not exist (or is not in your organization). |
| `ConflictException` | The record is in the wrong state, a rule blocks it, or it changed (409, 412). The message says why. For a partner: `partner_quota`, `tenant_not_ready`, `employee_has_account`, `user_linked_elsewhere`. |
| `ValidationException` | 422. `fields()` says what is wrong, for example `['name' => 'Enter a name.']`. |
| `RateLimitException` | 429. `retryAfter()` is the number of seconds to wait. |
| `ServerException` | EZ HR failed (5xx), including maintenance. |
| `ConnectionException` | No answer: network, DNS or timeout. |
| `InvalidWebhookException` | A webhook that is not genuine: no or wrong signature, a replay, or not an EZ HR event. Answer 400 and do nothing. |

```php
use EzHr\Laravel\Exceptions\ValidationException;

try {
    EzHr::companies()->departments()->create($cid, []);
} catch (ValidationException $e) {
    report($e->fields());   // ['name' => 'Enter a name.']
}
```

## Troubleshooting

| You see | Cause | Fix |
| --- | --- | --- |
| `EZHR_CLIENT_KEY is not set` (or another `EZHR_*`) | A setting is missing | Add it to `.env`; run `php artisan config:clear`. |
| `AuthenticationException`, code `invalid_client` | Wrong client key or secret, a revoked key, or the secret was regenerated | Copy the keys again from the SDK page; regenerate if the secret is lost. |
| `SdkDisabledException`, code `sdk_disabled` | EZ HR has turned the SDK off for your organization | Ask EZ HR to turn it on (button on the SDK page). |
| `ForbiddenException`, `sdk_ip_not_allowed` | Your server's IP is not on the key's allow-list | Add the server's public IP to the key, or clear the list. Behind a proxy EZ HR must trust it (`TRUSTED_PROXIES`). |
| `ForbiddenException`, `sdk_domain_mismatch` | `APP_URL`'s host is not the key's domain | Fix `APP_URL`, set `EZHR_APP_HOST`, or edit the key's domain. |
| `ForbiddenException`, `sdk_route_not_allowed` | You called a route a key cannot use (`/me`, auth, platform, keys) | Use the HR methods instead; see [What a key cannot do](#what-a-key-cannot-do). |
| `ConflictException`, `email_not_configured` | The action sends an email and the organization has no SMTP settings | Save them with `security()->email()->save(...)` (or in the dashboard). |
| `ConflictException` about a plan limit | The plan allows no more of that | Upgrade the plan or remove something. |
| `ValidationException` | A field is missing or wrong | Read `$e->fields()`; check the [method reference](docs/REFERENCE.md) for the required fields. |
| `NotFoundException` for something that exists | It belongs to another organization, or the id is wrong | Check the id and which organization your key belongs to. |
| `RateLimitException` | More than 300 requests a minute | Wait `retryAfter()` seconds; batch or slow the loop. |
| `ConnectionException` | EZ HR cannot be reached | Check `EZHR_BASE_URL`, DNS, firewall and timeouts (`EZHR_TIMEOUT`). |
| A job times out waiting for payroll | The worker is busy or stopped | Raise `timeout:` in `waitUntil()`; ask whoever runs EZ HR to check the worker. |

Always quote `$e->requestId()` when you ask EZ HR support for help.

## Logging

Two events fire around every request: `EzHr\Laravel\Events\RequestSending` and `ResponseReceived` (method, path, status,
milliseconds, request id). They never carry a body or a token, so they are safe to log:

```php
Event::listen(ResponseReceived::class, fn ($e) => Log::info("EZ HR {$e->method} {$e->path} {$e->status} {$e->milliseconds}ms"));
```

## Testing your code

`EzHr::fake()` answers every EZ HR call from an array, with no server and no configuration:

```php
EzHr::fake([
    'GET /v1/companies/{cid}/employees' => ['data' => [['id' => 'e1', 'firstName' => 'Sara']]],
    'POST /v1/org/companies' => fn ($request) => ['id' => 'c1', 'legalName' => $request['legalName']],
    'GET /v1/employees/{id}' => Http::response(['error' => ['code' => 'not_found', 'message' => 'No such person.']], 404),
]);

$this->post('/sync');

EzHr::assertSent('POST /v1/org/companies');
EzHr::assertSentCount(2);
```

A call you did not fake answers `404 not_faked` and names the route, so a forgotten fake is easy to find.

## Configuration

`php artisan vendor:publish --tag=ezhr-config` copies `config/ezhr.php`.

| Setting | Environment variable | Default | Meaning |
| --- | --- | --- | --- |
| `base_url` | `EZHR_BASE_URL` | none | Address of EZ HR, no trailing slash. **Required.** |
| `client_key` | `EZHR_CLIENT_KEY` | none | From the SDK page. **Required.** |
| `secret_key` | `EZHR_SECRET_KEY` | none | From the SDK page. **Required.** |
| `app_host` | `EZHR_APP_HOST` | host of `APP_URL` | Sent to EZ HR and compared with the key's domain. |
| `timeout` | `EZHR_TIMEOUT` | 30 | Seconds for a whole request. |
| `connect_timeout` | `EZHR_CONNECT_TIMEOUT` | 10 | Seconds to connect. |
| `retries` | `EZHR_RETRIES` | 2 | Retries for safe requests. |
| `cache_store` | `EZHR_CACHE_STORE` | default store | Where the 15-minute token is kept. Use a store shared by all your servers and workers (Redis), not `array`. |
| `cache_prefix` | `EZHR_CACHE_PREFIX` | `ezhr` | Prefix for the cache keys. |
| `user_agent_suffix` | `EZHR_USER_AGENT_SUFFIX` | none | Added to the User-Agent. |
| `partner_key`, `partner_secret` | `EZHR_PARTNER_KEY`, `EZHR_PARTNER_SECRET` | none | A SaaS partner's key, instead of `client_key` and `secret_key`. |
| `webhook_secret` | `EZHR_WEBHOOK_SECRET` | none | The signing secret of your webhook. |

Commands: `php artisan ezhr:install` (publish config, print `.env` lines) and `php artisan ezhr:test-connection`.

## Versioning and updates

Semantic versioning: a new EZ HR operation is a minor release, a changed method signature is a major one. Read
[CHANGELOG.md](CHANGELOG.md) before a major update. `composer update ezhr/laravel-sdk` installs the newest release
allowed by your constraint (`^1.0` means any 1.x).

## License

MIT
