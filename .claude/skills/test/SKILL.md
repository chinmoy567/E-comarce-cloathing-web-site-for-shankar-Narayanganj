---
name: test
description: Testing strategy, repo test mechanics, and required coverage for Frabrilike, this Bangladesh e-commerce platform — the Pest (on PHPUnit) + real-MySQL test-database patterns for the Laravel app, the per-slice "Tests required" contract in .claude/implementation specs/, and proven techniques for the high-risk rules in .claude/project requirment documents/ (order/payment/shipment state machine, RBAC matrix, coupon/checkout money, rate limiting, non-enumeration, external-provider isolation).
when_to_use: Use before writing, extending, auditing, or debugging any test in laravel/tests; when a spec slice (01–23) needs its Tests-required list implemented or checked; when a fix needs a regression test; when a suite fails, skips, or flakes. Invoke as /test <spec-number | area | test-file>, e.g. /test 12, /test coupon, /test tests/spec-10-coupon/CouponValidatorTest.php.
argument-hint: "[spec-number | area | test-file]"
type: skill
version: 4.0
priority: high
---

# Test Skill

**For**: Frabrilike (frabrilike.com) — Bangladesh fashion & clothing e-commerce.
**Purpose**: tests that would actually catch a spec violation in business-rule code, written the way this repo writes tests, and run for real.

| File | Read it when |
| --- | --- |
| `SKILL.md` (this file) | Always — mechanics (Part A), workflow (Part B), rules every slice inherits (Part C) |
| [`recipes.md`](recipes.md) | Before using a technique: concurrency, deadlock, failure injection, time, money, key-set leak guards, non-enumeration, rate limits, RBAC and state-machine harnesses, idempotency, provider stubs, source-scan invariants, sabotage check |
| [`coverage.md`](coverage.md) | Before testing a risk area or a spec slice: per-area checklists and the spec 01–21 map of traps and must-not-miss cases |

**Invoked with arguments** (an `ARGUMENTS:` line at the end of this skill): treat them as the target. A spec number (`12`) → run the Part B workflow for `.claude/implementation specs/12-*.md`. An area (`coupon`, `rbac`, `state machine`) → the matching `coverage.md` section. A test file → extend or triage that file. With no argument, take the target from the conversation.

> **Stack.** The application under test is the Laravel 12 app in `laravel/` (spec 23). The original Vitest suites in `backend/tests/` are the **checklist** for the conversion: every one of them needs a Pest counterpart in the same spec folder before it is retired (spec 23 §9). Don't add new Vitest tests.

---

## 0. What a test is checked against

1. **PRDs** — `.claude/project requirment documents/`. `07-order-state-machine.md` §5.21 outranks every other file for order/payment/shipment states; `06-rbac.md` §5.18 is the permission matrix. The narrative diagrams in `03-payment-order.md` §3.3/§3.11 and `04-courier-shipment.md` §4.12/§4.13 are illustrative — never test against them.
2. **The slice's implementation spec** — `.claude/implementation specs/NN-*.md`. Its numbered `## Tests required` list plus its `## Acceptance criteria` list are the slice's test contract: every item gets at least one test, or an explicit gap with a reason. Where a spec and a PRD disagree, the PRD wins — flag the spec.
3. **The code is what is under test, never the oracle.** Expected values — matrix tiers, transition tables, error messages, worked money examples — are transcribed into the test from the PRD, not read from `app/`. The permission-seed test is the model: *"That duplication is the point."*

---

# Part A — How this repo tests

## A.1 Runner and layout

| | |
| --- | --- |
| Runner | Pest (on PHPUnit), `composer require --dev pestphp/pest pestphp/pest-plugin-laravel` |
| Config | `laravel/phpunit.xml` — one `<testsuite>` per spec folder (`spec01`, `spec02`, …, `shared`) |
| Bootstrap | `tests/Pest.php` (`uses(Tests\TestCase::class)->in(...)`, `RefreshDatabase` for database suites) and `tests/TestCase.php` |
| Files | `tests/spec-NN-<area>/<Thing>Test.php`; helpers in `tests/Support/`; provider fixtures in `tests/fixtures/<provider>/` |
| HTTP | Laravel's test client: `$this->get()`, `postJson()`, `actingAs($user, 'admin')`, `withSession()`, `from()`; assertions `assertStatus`, `assertJsonPath`, `assertSee`, `assertRedirect` |
| Fakes | `Http::fake()`, `Mail::fake()`, `Queue::fake()`, `Event::fake()`, `Storage::fake()`, `$this->travel()` / `Carbon::setTestNow()` |
| Browser JS | No JS test runner is used. Blade output is asserted from the HTTP response (`assertSee`, DOM-free string/regex checks, `assertSeeInOrder`). Alpine.js behaviour that matters for business rules is always backed by a server rule, which is what is tested. Ask the user before adding any browser-testing dependency (e.g. Dusk). |

Pest + Laravel's testing helpers are the whole toolkit. Never add a second test framework, assertion library, or HTTP-mocking server.

## A.2 The test database — where it is, and how not to damage it

- Tests run against a **separate MySQL database** (`frabrilike_test`), configured in `.env.testing` and forced in `phpunit.xml` (`<env name="DB_DATABASE" value="frabrilike_test" force="true"/>`). It is never the live database and never the staging database.
- **Never SQLite.** Generated-column uniques, CHECK constraints, InnoDB row locks, deadlocks and the status-write trigger are part of what is tested; SQLite has different semantics and would pass tests that MySQL fails.
- `tests/TestCase.php` refuses to run (throws in `setUp()`) unless `config('database.connections.mysql.database')` ends with `_test`. That check is the guard against `RefreshDatabase` wiping a real database.
- `RefreshDatabase` migrates once per run and wraps each test in a transaction. **Concurrency tests cannot use it** (a second connection cannot see uncommitted rows): they use `DatabaseMigrations` or `DatabaseTruncation` in their own file instead (recipes R1).
- Seeders that tests rely on (permissions, couriers, shipping zones) run in `beforeEach` with `$this->seed(PermissionSeeder::class)` — never against a shared pre-seeded state.
- The MySQL server version should match production (MySQL 8 or MariaDB 10.6+). Run the suite on both once before launch (spec 23 acceptance 3).

## A.3 Suite shapes — pick one, don't invent a fifth

| Shape | Use for | How |
| --- | --- | --- |
| **S1** Service + DB | service business rules, model contracts | `uses(RefreshDatabase::class)`; call the service from the container (`app(OrderStateMachine::class)`) |
| **S2** HTTP + DB | routes: Form Request validation, guards, gates, limiters, status codes, response/view shape | `actingAs(...)`, `postJson()`/`post()`, real middleware |
| **S3** Raw-SQL constraint | CHECKs, generated-column uniques, FKs, triggers — bypassing models | `DB::insert`/`DB::update` with bindings; expect `QueryException` with the MySQL error code / constraint name |
| **S4** No database | pure functions (`Phone`, money rounding, link/metadata/JSON-LD builders), source scans, `arch()` tests | plain Pest `it()` / `arch()` |

**S1 skeleton**:

```php
<?php
// tests/spec-07-order-state-machine/OrderTransitionsTest.php
// Spec 12 tests 1–4; PRD 07 §5.21.1, §5.21.3. Real DB: the transition table and locks are the subject.
use App\Enums\OrderStatus;
use App\Services\Orders\OrderStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(\Database\Seeders\PermissionSeeder::class);
    $this->machine = app(OrderStateMachine::class);
});

it('rejects PENDING_CONFIRMATION → PROCESSING (§5.21.10, spec 12 test 2)', function () {
    $order = Order::factory()->bkash()->create();
    expect(fn () => $this->machine->transitionOrderStatus($order->id, OrderStatus::PROCESSING, systemContext()))
        ->toThrow(InvalidTransition::class);
    expect($order->fresh()->order_status)->toBe(OrderStatus::PENDING_CONFIRMATION);
});
```

**S2 skeleton**:

```php
<?php
// tests/spec-02-admin-rbac/ManagerAccountsApiTest.php
uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(\Database\Seeders\PermissionSeeder::class));

it('refuses manager creation by a Manager (§5.14 Rule 2, spec 03 test 3)', function () {
    $manager = User::factory()->manager()->create();
    $this->actingAs($manager, 'admin')
        ->postJson('/admin/managers', ['user_identifier' => 'm2', 'password' => 'Str0ngPassword!'])
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'FORBIDDEN');
    expect(User::where('user_identifier', 'm2')->exists())->toBeFalse();
});
```

Rules these encode:

1. **The `_test` database guard** in `TestCase` — never weaken it.
2. **Guard-specific auth**: `actingAs($user, 'admin')` or `actingAs($user, 'customer')` — never the default guard, so guard separation is exercised.
3. **CSRF**: Laravel disables CSRF verification in tests by default. CSRF tests opt back in with a dedicated middleware-enabled test (`$this->withMiddleware(VerifyCsrfToken::class)`) or by asserting `419` through a request without the token in a test that does not use the default bypass (recipes R9).
4. **Factories** live in `database/factories/`; states (`->manager()`, `->bkash()`, `->confirmed()`) keep tests short. A factory never bypasses the state machine to produce a status that the machine could not reach.
5. **Clean state per test** comes from `RefreshDatabase` (transaction rollback), not from manual deletes, except in concurrency files.

## A.4 Guards check values, not presence

`.env.testing` sets **fake** provider credentials (`PATHAO_*`, `STEADFAST_*`, `BD_COURIER_*`, `META_*`) and `MAIL_MAILER=array`. Every outbound call is faked with `Http::fake()` (and `Http::preventStrayRequests()` in `TestCase::setUp()`), so a test can never reach a real provider. A test that needs a real provider does not exist in this suite.

## A.5 Timeouts and parallelism

- Database suites run serially by default. If `php artisan test --parallel` is used, each process gets its own `frabrilike_test_N` database (Laravel's parallel testing does this); concurrency files are excluded from parallel runs with `@group serial`.
- Never add retries or sleeps to make a test pass.

## A.6 Suites and naming

- Every spec folder is a `<testsuite name="specNN">` in `phpunit.xml`, listed by directory. Shared infrastructure tests are the `shared` suite.
- Files are named `<Thing><Layer>Test.php` with layer ∈ `Schema` (S3), `Seed`, `Service`, `Api` (S2), `Page` (Blade S2), `Middleware`, `Arch` (source/architecture scans). Examples: `OrderStateMachineServiceTest.php`, `AdminManagersApiTest.php`, `ProductPageSeoTest.php`.
- Shared helpers go in `tests/Support/` (namespaced `Tests\Support`) and are created only when a second suite needs them. Provider fixtures go in `tests/fixtures/<provider>/`, with a `SOURCE.md` naming where each file came from (recipes R12).

## A.7 Running and reporting

| Goal | Command (from `laravel/`) |
| --- | --- |
| Everything | `php artisan test` |
| One slice | `php artisan test --testsuite=spec12` |
| One file | `php artisan test tests/spec-10-coupon/CouponValidatorTest.php` |
| One test | add `--filter="<name substring>"` |
| Static checks | `./vendor/bin/pint --test` (style) and `./vendor/bin/phpstan analyse` (if configured) |

**Report what really happened.** A suite that could not reach the MySQL test database is *unverified*, never *passing* — say "unverified: no test database" in the verdict.

## A.8 Style

- Each file opens with a comment giving the spec, the item numbers, and the PRD sections under test, plus a sentence on *why this level* (usually: a mock would assert nothing).
- Test names state the rule and cite the item: `it('rejects PENDING_CONFIRMATION → PROCESSING (§5.21.10, spec 12 test 2)')`.
- **Datasets over a transcribed table are the house style** for matrix rows and transition edges (`it('%s matches the §5.18 matrix', …)->with(MATRIX)`). Each row becomes its own named test. Looping over rows inside one `it` is banned — it stops at the first failure and names nothing.
- **Assert the actual claim, not an incidental count** that later slices legitimately change. Spec-fixed numbers (47 permissions, 8 divisions) are fine.
- **Assert specific error identity**: `->assertJsonPath('error.code', 'INVALID_TRANSITION')->assertStatus(409)`, `toThrow(InvalidTransition::class)`, or for S3 a `QueryException` whose `errorInfo[1]` is the MySQL code (1062 duplicate key, 3819 CHECK violation, 1452 FK, 1644 `SIGNAL`) and whose message names the constraint — never a bare `toThrow()`.
- **Negative assertions must not pass vacuously**: for "unchanged", read before *and* after and compare; for "nothing written", count rows scoped to the fixture's ids.
- No comments restating an assertion.
- **Test data**: Bangladesh mobiles `01[3-9]XXXXXXXX`, distinct per test; `@example.com` emails; RFC 5737 IPs (`192.0.2.x`, `198.51.100.x`, `203.0.113.x`) via `$this->withServerVariables(['REMOTE_ADDR' => …])`; unknown-but-well-formed UUID `00000000-0000-4000-8000-000000000000`; provider ids `TEST-ONLY-…`. bcrypt cost 12 is slow: hash fixture passwords once per file, or set `BCRYPT_ROUNDS=4` in `.env.testing` (the production cost is asserted separately in spec 02).

---

# Part B — Workflow

## B.1 Steps

1. **Pin the target**: a spec slice, feature, bug, or failing file. To find the slice for a keyword: `grep -l "<keyword>" ".claude/implementation specs/"*.md`.
2. **Read** the slice's `## Tests required` and `## Acceptance criteria`, then every PRD section they cite (§5.21 or §5.18 in full whenever touched), then the slice's entry and area section in `coverage.md`.
3. **Read the implementation**: the service or route under test, the exceptions it throws, the tables it writes, and the migration's constraint names. If something isn't implemented yet, that item is a gap ("blocked: not implemented") — never invent the API. During the conversion, also read the matching Vitest suite in `backend/tests/` so no case is lost.
4. **Write the traceability plan before any test**: each numbered item → test file → shape (S1–S4) → recipe (R#). This becomes the report table.
5. **Write the tests in risk order** (C.1), reading each recipe you use.
6. **Run** each new file, then the slice suite, then the whole run (which catches state leaking between files).
7. **Sabotage-check** each tier-1/2 guard a suite exists to protect (recipes R18): break it, watch the test fail, restore byte-identically.
8. **Run the static checks** you have configured.
9. **Report** in the B.5 format.

## B.2 Choosing the level

| Claim | Level | Shape |
| --- | --- | --- |
| A DB constraint / CHECK / trigger / generated-column unique exists and bites | raw SQL, bypassing models | S3 |
| A model or service contract | real DB | S1 |
| A business rule in a service (transition, stock, coupon, pricing, cascade) | real DB, call the service; external providers faked | S1 |
| HTTP contract: Form Request validation, guards, gates, limiter, non-enumeration, key-set, status codes, CSRF | Laravel test client + real DB | S2 |
| Blade page contract: head tags, JSON-LD, which buttons render, no internal fields | Laravel test client on the page route | S2 |
| A pure function (phone, rounding, link/metadata/JSON-LD builders) | plain unit | S4 |
| Architecture invariant (single writer of status columns, single `wa.me` builder, no `env()` outside config) | Pest `arch()` or source scan (R14) | S4 |

When the PRD says a rule must hold at the database — role CHECK (§5.19), stock `CHECK`, Transaction ID uniqueness, the direct-status-write guard — test it at **both** levels: S3 at the data layer, and S1/S2 through the app.

## B.3 Mocking policy

- **Never mock**: MySQL; `DB::transaction()`; models/services under a business-rule test; guards, gates and `PermissionService`; `OrderStateMachine`; the coupon engine; pricing (`CartPricingService`, `ShippingCalculator`, `CheckoutPricing`); Form Requests. A mocked test here passes while the real logic is broken.
- **Always fake at the boundary**: Pathao, Steadfast, the risk provider, Meta CAPI, SMTP — `Http::fake()`, `Mail::fake()`; a test never makes a real network call (`Http::preventStrayRequests()`). Storage uses `Storage::fake()` except where the disk behaviour itself is under test.
- **Allowed**: `Queue::fake()` / `Event::fake()` when the claim is "this was dispatched (after commit)"; otherwise run the sync queue so the job's effect is asserted. `$this->travel()` / `Carbon::setTestNow()` for time (R4).
- **Failure injection is not mocking**: R3 forces a real transaction to fail at a chosen step while everything stays real.

## B.4 When a test fails or flakes

1. Re-read the rule. Decide whether the test or the implementation is wrong.
2. **If the implementation is wrong**, keep the test asserting the documented behaviour and report file:line plus the section. Don't fix `app/` unless the user asked — that is `backend-builder`'s job. Never bend, `->skip()`, `->todo()`, or delete the test to get green.
3. **If the test is wrong**, fix it and say what was wrong.
4. **If the spec is ambiguous**, take the most conservative documented reading and name the ambiguity in the report.
5. **If the environment is the cause** (no test database, wrong MySQL version, missing PHP extension), report it as environment, never as pass or fail.
6. **If it flakes**, find the cause: shared state across tests, a concurrency file using `RefreshDatabase`, dependence on real time, or a query without `ORDER BY`. Never hide it with retries, sleeps, or longer timeouts.

A new value set without its PHP enum (or an enum case without the matching CHECK value) fails the enum-parity test **by design**. The fix is the enum plus the CHECK, never a skip.

## B.5 Report format

1. **Verdict**: one line, including "unverified — no test database" when that is the case.
2. **Traceability table**: item # | required test (short) | test (`file › name`) | PASS / FAIL (impl bug) / SKIPPED (why) / GAP (why).
3. **Commands run**, with the real passed/failed/skipped counts and whether the MySQL test database was reachable.
4. **Static checks** result.
5. **Implementation bugs found**: file:line, the rule violated (section), and the reproducing test.
6. **Ambiguities** and the interpretation taken.
7. **Sabotage checks**: file, guard, and the test that caught it.
8. **Files added/changed**: tests, helpers, fixtures, factories, `phpunit.xml` suites.

---

# Part C — Rules every slice inherits

## C.1 Priority (risk order)

1. **State machine** — `07` §5.21; specs 11–15.
2. **RBAC** — `06` §5.10–5.19; spec 03, plus the matrix rows in every admin slice.
3. **Money** — coupon engine, cart pricing, shipping, order totals: `10` §8; specs 09, 10, 21, 11.
4. **Abuse resistance** — rate limits, auth/OTP, non-enumeration, uploads, CSRF, risk check: `11`, `02` §2.5, `09`; specs 04, 06, 08, 15, 16.
5. **Everything else** — catalogue CRUD, SEO, CMS, Meta, WhatsApp, reports. Standard coverage, except that `Purchase` timing (spec 18) rides on tier 1.
6. **Conversion integrity** — spec 23: schema parity, import, verification, password/token migration. Tier 1 during the cut-over window.

When time is limited, tiers 1–3 are where an untested regression causes real financial or security harm.

## C.2 Cross-cutting assertions — apply every one that fits

- **Status independence** (§5.21.11): any change to one of order, payment, or shipment status asserts the other two unchanged, unless the edge is a documented cascade.
- **Audit trail** (§5.15 rule 10, §5.21.11): every status change, grant/revoke, and admin mutation asserts its history/audit row — previous value, new value, actor (type and user), reason where required, timestamp.
- **Server authority** (CLAUDE.md §3, §8.16, §11.8): a client-supplied price, subtotal, discount, total, shipping, status, `now`, or permission field is **rejected with 400** by the Form Request's unknown-field rule, not silently ignored. Test with a tampered body.
- **Non-enumeration** (§2.5, §2.9.7, §4.16, §8.22, §11.2): exists and not-exists responses are identical in status and body (R7).
- **Leak guards**: public and customer payloads (JSON and the data passed to views) are asserted by exact key set (R6), never by a "doesn't have" list.
- **Admin routes**: one test per §5.18 row the route gates. `ASSIGNED` rows are tested both ungranted (403) and granted. Unauthenticated gets 401/redirect to `/admin/login`; a `customer`-guard session is rejected (R9).
- **Rate-limited routes**: the under-limit / over-limit pair (R8).
- **List routes**: bounded pagination — `page_size` over 100 → 400, default 20.
- **CSRF**: every state-changing web route rejects a request without a token (419); webhooks are the only exemption and verify a signature/token instead.
- **Idempotency** where the PRD requires it: same input twice, and out of order (R11).
- **Concurrency** wherever a counter, status, or unique row is contended (R1). **Atomicity** wherever the PRD says "single transaction": forced failure at each step leaves nothing (R3).
- **Brand**: customer-facing output — titles, metadata, canonical URLs, email — says **Frabrilike** / `https://frabrilike.com`, read from `config/site.php` / `APP_URL`, never a placeholder name.

## C.3 General rules

- **Do not mock the database or the permission-check layer** in tiers 1–3. Use the real MySQL test database via S1/S2, never SQLite or an in-memory fake with different semantics.
- **Test against §5.21 and §5.18 directly.** If a narrative doc disagrees, §5.21/§5.18 wins — flag the narrative doc rather than testing to match it.
- **A backend feature touching status, RBAC, or money is not done** until these tests exist and pass, the same way `backend-builder` treats an unvalidated status transition as incomplete.
- **When `security-reviewer` or `architect-reviewer` flags a shipped bug**, add a regression test that reproduces it as part of the fix.
- **Keep transcribed oracles in step**: MATRIX ↔ §5.18, enum parity ↔ every value set, transition tables ↔ §5.21 (R17). When the PRD changes, update the transcription; never edit it to match the code.
- **A test that has never run — or never failed — is not coverage.** Run it, sabotage-check the guards that matter, and report the real result.

## Commit and push after every change (mandatory, `CLAUDE.md` §12)

This rule has no exceptions. After **every single small change** you make (one fix, one
migration, one view, one test file, one doc edit), as soon as it is verified:

1. Run the relevant tests/checks. Never commit or push broken code.
2. Check `git status` and the staged diff. Stage **only the files you changed, by explicit
   path** (never `git add -A` / `git add .`), and never stage `.env*`, keys, tokens or
   credential files.
3. Commit one small, focused change with a clear message
   (e.g. `feat(cart): ...`, `fix(checkout): ...`, `test(spec12): ...`, `docs: ...`).
4. Push to the GitHub remote (`git push`) right after the commit.
5. Never batch unrelated changes, never leave finished work uncommitted or unpushed,
   never force-push, rewrite history, or skip hooks (`--no-verify`).
6. If a commit or push fails (hook, conflict, auth), stop and fix the cause or report it.
   Do not work around it silently.

A change is not "done" until it is committed **and** pushed. Report the commit hash in
your summary.
