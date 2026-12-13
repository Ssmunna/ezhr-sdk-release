# Changelog

All notable changes to this package. Format: [Keep a Changelog](https://keepachangelog.com), versions follow [SemVer](https://semver.org).

## [Unreleased]

## [1.5.0] - 2026-12-13

### Added
- `me()->setName(['name' => ...])` (`PUT /v1/me/name`): a person changes the name shown for their own account. An employee's HR record keeps its own name. 360 methods (280 organization, 59 self-service, 21 partner).

## [1.4.0] - 2026-12-13

### Added
- **Group reports** (the Reports page of the Organization panel). `reports()->group()`: `list`, `get($key)` and `export($key, ['format' => 'csv'|'xlsx'|'pdf'])` give the report library added up over the companies the key may read: counts, hours and days are added, percentages are worked out again from the added counts. Each report has a `companies` table (`groupBy` => `company`, or `country` to add the companies of a country up). `payroll_cost` and `travel_cost` are never added across currencies: they carry one block per currency in `currencies`. `reports()->groupScheduled()`: `list`, `create`, `update`, `delete`, `run`, to have a group report made and mailed on a schedule (`timezone` is where `atTime` is read). 280 organization methods.
- New report `attendance_rate` (company and group): days attended out of days expected; a half day counts as half, holidays, days off and approved leave are not counted. `reports()->list/get/export` accept the key `attendance_rate`.
- Schedules carry `scope` (`company` or `group`) and `timezone`; `companyId` is null for a group schedule.

## [1.3.1] - 2026-12-13

Same as 1.3.0, which was never published (the release workflow could not push to the release repository).

### Added
- `leave()->requests()->setRevertScope($id, ['scope' => 'today' | 'remaining'])`: after a check-in on a day of approved leave, chooses to give back only that day or the rest of the leave too. `me()->attendance()->checkIn()` returns `leaveRevert` (the request that was sent for approval) and `pendingLeave`. `Location` carries `isDefault` and accepts it on create and update. 263 organization methods.
- `recruitment()->jobForm()`: the form a company posts jobs with (a circular). `get`, `startDraft`, `version`, `saveDraft($id, ['fields' => [...]])`, `discardDraft`, `publish($id, ['note' => ...])` and `restore`. HR edits a draft and publishes it; a job keeps the version it was made with. `recruitment()->jobs()->create/update` take `answers` (the custom fields, by key); jobs carry `formVersionId`, `formVersion` and `answers`. 270 organization methods.
- `recruitment()->applicationForm()`: the form applicants fill in on the public page of a job. `get` and `startDraft`; its versions are saved, published, restored and discarded with `recruitment()->jobForm()`, which works for both forms. Candidates carry `formVersionId` and `answers`. Form fields take the types `email`, `phone` and `url`. 272 organization methods.
- Jobs carry `applyUrl`, the public page where anyone can read the circular and apply without signing in (only while the job is open). Job form fields take `internal` to keep a field off that page. The public page itself is not an SDK method.
- `me()->setTimezone(['timezone' => 'Asia/Dhaka'])` and `timezone` on `me()->get()`: the timezone a person reads times in (display only). 58 self-service methods.

### Fixed
- Uploading a CSV or Excel file by path (for example `imports()->create($cid, ['fileId' => '/path/file.csv'])`) no longer fails with "This file type is not allowed for import files" on systems where content sniffing calls a CSV `text/plain`: for those the file extension decides the type.

## [1.2.1] - 2026-12-09

### Added
- `me()->attendance()->checkIn()` accepts `lateReason`: the first check-in of a day after the shift start plus grace needs one (422 `late_reason_required` otherwise; an offline replay without one is flagged `no_late_reason`). `me()->attendance()->today()` returns `lateAfter`, and the day board and month carry `lateReason`.

## [1.2.0] - 2026-11-29

### Added
- `companies()->moveInOrgChart($cid, ['id' => ..., 'managerId' => ..., 'index' => ...])`: puts a person under a manager (or at the top) at a place among the people who report to that manager. 262 organization methods.

## [1.1.0] - 2026-11-29

### Added
- **Partners (a SaaS with many tenants).** `EzHr::partner()` signs tenants up as organizations and manages them (`tenants()`: create, get, list, update, suspend, resume, delete, retry, `waitUntilActive()`), their stores (`stores()`: create, list, get, close, with `copyFrom` to take the setup of another store), the people of the SaaS (`users()`: link, get, unlink) and the webhook (`webhook()`). One partner key replaces a key per tenant.
- `EzHr::forTenant($ext)`: the 261 organization methods as one tenant's Owner, for system work.
- `->asUser($userExt)->me()`: a person's own work through a token that carries their own roles, scope and approvals. 57 employee self-service methods (leave, attendance, payslips, expenses, travel, assets, helpdesk, performance, training, notifications and more).
- `EzHr::webhooks()->verify($request)` checks the signature and age of a webhook and reads the event; `Webhooks::sign()` makes a signed delivery for your own tests.
- Settings `EZHR_PARTNER_KEY`, `EZHR_PARTNER_SECRET` and `EZHR_WEBHOOK_SECRET`.
- `EzHr::fake()` answers the partner, tenant and person token exchanges.
- 78 new methods in the method reference; every operation of the API that a partner needs now has an SDK method (339 in all).

### Changed
- Nothing for an organization key: the same methods, the same behaviour. A new `TokenSource` interface sits behind the token manager.

## [1.0.0] - 2026-11-26

### Added
- Package core: configuration, token exchange with caching, HTTP layer (retries, error mapping, events), pagination, file upload, `ezhr:install` and `ezhr:test-connection`.
- Resources: organization, roles, users, security (with email settings), audit, privacy, companies (grades, departments, locations, org chart), employees (bank, compensation, documents), files, imports, policies, e-sign, announcements, holidays, celebrations and support tickets.
- A local file path, `SplFileInfo` or `UploadedFile` can be given wherever a `fileId` is expected; it is uploaded first.
- Resources: approvals (with workflows), leave (types, settings, requests), attendance (shifts, rota), payroll (settings, runs, adjustments, exports, profile).
- `payroll()->runs()->waitUntil($id)` polls a pay run until its calculation is done (it throws if the run fails or the time runs out).
- Resources: expenses, travel, assets, helpdesk, recruitment, performance, training and reports. Every organization-level EZ HR operation (261) now has an SDK method.
- Receipts: a local file in `expenses()->record()` (`fileId`) and in `travel()->claims()->record()` (`fileIds`) is uploaded as a receipt first.
- `EzHr::fake()` and `EzHr::assertSent()` for testing your own code without an EZ HR server.
- Full README and a method reference (`docs/REFERENCE.md`).
