# EZ HR for Laravel

Everything an organization can do in EZ HR, from your Laravel app: people, leave, attendance, payroll, expenses, travel,
assets, helpdesk, recruitment, performance, training, reports and more. It works with the same rules the EZ HR web app
uses, so nothing is skipped and nothing behaves differently.

```php
use EzHr\Laravel\Facades\EzHr;

$employees = EzHr::employees()->list($companyId);
$run = EzHr::payroll()->runs()->create($companyId, ['month' => '2026-11']);
$run = EzHr::payroll()->runs()->waitUntil($run['id']);   // the calculation runs in the background
```

- PHP 8.2 or newer, Laravel 10, 11, 12 or 13.
- 261 methods, one for every organization-level operation. See the [method reference](docs/REFERENCE.md).

## Install

The package is installed straight from its GitHub repository, so add the repository to your app's `composer.json` once:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/Ssmunna/ezhr-sdk-release" }
]
```

Then:

```bash
composer require ezhr/laravel-sdk
php artisan ezhr:install
```

`composer update` picks up every new release that fits your version constraint.

> Composer reads GitHub through its API, and anonymous use has a low rate limit. On a CI server, give Composer a
> read-only token once: `composer config -g github-oauth.github.com <token>`. Without one it falls back to `git clone`,
> which is slower but works.

## Get your keys

1. In EZ HR open **Organization panel, SDK**. If the page says the SDK is not enabled, press **Ask EZ HR to enable it**:
   Platform Admin turns it on for each organization.
2. **Create key.** Give it a name, the **domain** of your Laravel app (the host of `APP_URL`, for example
   `app.example.com`, or `*.example.com`) and, if you can, the **IP addresses** your server calls from.
3. Copy the client key and the secret key. **The secret is shown once.**

Put them in `.env`:

```dotenv
EZHR_BASE_URL=https://your-ezhr-address
EZHR_CLIENT_KEY=ezk_...
EZHR_SECRET_KEY=ezs_...
```

Check the connection:

```bash
php artisan ezhr:test-connection
```

```
 INFO  Connected.

 Organization .......... Acme Group (acme)
 Key ................... Payroll sync · app.example.com
 Permissions ........... 43
```

## Security

- **A key can do everything the organization's Owner can do.** Treat the secret like a database password.
- Use it **on your server only**. Never put the secret in browser code, a mobile app or a public repository.
- Set an **IP allow-list** on the key. The domain is sent by your app and can be forged by someone who has the key; an IP cannot.
- If a secret leaks, **Regenerate** it on the SDK page (the old secret and every token made with it stop at once) or **Revoke** the key.
- A key cannot manage keys, sign people in, or use the employee self-service routes (`/v1/me/*`). It acts as the organization, not as a person.
- Everything a key does is in the organization's audit log, named after the key ("SDK · Payroll sync").

## How it works

The package swaps the key pair for a short-lived token (15 minutes), keeps it in your cache, and renews it before it
ends and whenever EZ HR says it is no longer valid. Many queue workers share one token. You never handle tokens.
Set `EZHR_CACHE_STORE` to use a specific cache store (the default store is used otherwise).

## Using it

Every part of EZ HR is an accessor. Path parameters come first, then your data:

```php
$company = EzHr::companies()->create([
    'legalName' => 'Acme Trading LLC', 'country' => 'AE', 'currency' => 'AED', 'timezone' => 'Asia/Dubai',
]);
$cid = $company['id'];

EzHr::companies()->departments()->create($cid, ['name' => 'Finance']);
$employee = EzHr::employees()->create($cid, [
    'firstName' => 'Sara', 'lastName' => 'Khan', 'workEmail' => 'sara@acme.test', 'joinedOn' => '2026-01-05',
]);

EzHr::leave()->record($cid, ['employeeId' => $employee['id'], 'typeId' => $typeId, 'startOn' => '2026-12-14', 'endOn' => '2026-12-15']);
```

Methods return what EZ HR answers, as arrays. A method's PHPDoc lists its body fields (`name*` is required) and its
query parameters. EZ HR decides what is allowed, so you get its validation, approvals and audit trail.

### Pages

Long lists are paged. A page is iterable; `all()` walks every page, fetching the next one only when you reach it:

```php
foreach (EzHr::employees()->list($cid, ['status' => 'active'])->all() as $employee) {
    // ...
}
```

### Files

`EzHr::files()->upload($path)` uploads a file and returns it. Wherever EZ HR wants a `fileId`, you can pass a local file
path, an `SplFileInfo` or an `UploadedFile` instead, and it is uploaded first:

```php
EzHr::employees()->documents()->add($employeeId, ['kind' => 'Contract', 'name' => 'Contract', 'fileId' => storage_path('app/contract.pdf')]);
EzHr::expenses()->record($cid, [... 'fileId' => $request->file('receipt')]);
```

Methods that return a file (report exports, the import template) give a `Download`:

```php
$csv = EzHr::reports()->export($cid, 'headcount', ['format' => 'csv']);
$csv->saveTo(storage_path('app'));   // keeps the name EZ HR gave it
```

### Payroll runs

A pay run is calculated in the background. `waitUntil()` polls until it is ready and throws if the calculation fails:

```php
$run = EzHr::payroll()->runs()->create($cid, ['month' => '2026-11']);
$run = EzHr::payroll()->runs()->waitUntil($run['id'], ['review'], timeout: 120);
```

### Retries and idempotency

GET, PUT and DELETE are retried (twice, with a pause) after a connection error, 429, 502, 503 or 504, and `Retry-After`
is respected. A POST is retried only when it carries an idempotency key, which EZ HR honours:

```php
use EzHr\Laravel\Http\RequestOptions;

EzHr::attendance()->setRecord($cid, $body, RequestOptions::idempotencyKey('payroll-sync-2026-11-14'));
```

Change the number of retries with `EZHR_RETRIES`. EZ HR allows 300 requests a minute for each token.
`RequestOptions::ifMatch($etag)` sends `If-Match`; the latest answer's ETag and request id are in
`EzHr::connector()->lastResponse()`.

## Errors

Everything the package throws extends `EzHr\Laravel\Exceptions\EzHrException`. It has `status()`, `errorCode()` (for
example `validation_failed`), `fields()` and `requestId()` (quote it to support).

| Exception | When |
| --- | --- |
| `AuthenticationException` | The key or secret is wrong, revoked or regenerated. Check `.env`. |
| `SdkDisabledException` | Platform Admin has not turned the SDK on for your organization (or turned it off). |
| `ForbiddenException` | Refused: IP not allowed (`sdk_ip_not_allowed`), domain mismatch (`sdk_domain_mismatch`), a route a key cannot use (`sdk_route_not_allowed`), or a permission. |
| `NotFoundException` | The record does not exist. |
| `ConflictException` | The record is in the wrong state or changed (409, 412). |
| `ValidationException` | 422. `fields()` says what is wrong, for example `['name' => 'Enter a name.']`. |
| `RateLimitException` | 429. `retryAfter()` is the number of seconds to wait. |
| `ServerException` | EZ HR failed (5xx), including maintenance. |
| `ConnectionException` | No answer: network, DNS or timeout. |

```php
try {
    EzHr::companies()->departments()->create($cid, []);
} catch (ValidationException $e) {
    report($e->fields());   // ['name' => 'Enter a name.']
}
```

## Logging

Two events fire around every request: `EzHr\Laravel\Events\RequestSending` and `ResponseReceived` (method, path, status,
milliseconds, request id). They never carry a body or a token.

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

`php artisan vendor:publish --tag=ezhr-config` copies `config/ezhr.php`. The settings: `base_url`, `client_key`,
`secret_key`, `app_host` (default: the host of `APP_URL`), `timeout`, `connect_timeout`, `retries`, `cache_store`,
`cache_prefix`, `user_agent_suffix`. Each has an `EZHR_*` environment variable.

## Versioning and changes

Semantic versioning: a new EZ HR operation is a minor release, a changed method signature is a major one.
See [CHANGELOG.md](CHANGELOG.md).

## License

MIT
