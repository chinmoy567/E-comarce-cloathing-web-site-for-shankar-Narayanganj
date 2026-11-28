# Test Recipes — Frabrilike

Techniques for the claims this project's specs keep asking for, written for **Pest on Laravel 12 with a real MySQL test database**. Every recipe keeps the database real (`SKILL.md` B.3). Code is a skeleton: table, route, and class names are **illustrative**. Read the migration and the class under test first, and use their real names and error codes.

| # | Recipe | Typical specs |
| --- | --- | --- |
| R1 | Concurrency — exactly one winner | 02, 05, 08, 09, 10, 11, 13, 14 |
| R2 | Deadlock-free lock ordering | 05 |
| R3 | Atomicity — injecting a failure into a real transaction | 05, 06, 08, 09, 11, 12, 15 |
| R4 | Time — server clock, expiry, windows | 06, 08, 10, 13, 17 |
| R5 | Money — exact decimals and the PRD's worked examples | 09, 10, 11, 18, 20, 21 |
| R6 | Leak guards — exact key sets | 07, 15, 16, 17, 18, 20 |
| R7 | Non-enumeration — indistinguishable responses | 03, 04, 08, 10, 11, 15 |
| R8 | Rate limits — the under/over pair, keying, `Retry-After` | 04, 07, 08, 10, 15, 16 |
| R9 | RBAC matrix harness (+ guards and CSRF) | 03, 05, 06, 10, 13, 14, 16, 17, 20, 21 |
| R10 | State-machine harness | 11, 12, 13, 14, 15 |
| R11 | Idempotency and replay | 03, 11, 14, 15, 20 |
| R12 | External providers — `Http::fake()` and recorded fixtures | 14, 15, 16, 18 |
| R13 | Post-commit side effects and failure isolation | 12, 18 |
| R14 | Source-scan and `arch()` invariants | 01, 07, 12, 18, 19 |
| R15 | Mass-assignment and unknown-field negative tests | any |
| R16 | Log and error-message hygiene | 01, 04, 14, 16 |
| R17 | Keeping transcribed oracles and enum parity in step | 02, 03, 12 |
| R18 | Sabotage check — proving a test can fail | tiers 1–2 |

Useful MySQL error codes (`$e->errorInfo[1]` on `Illuminate\Database\QueryException`): `1062` duplicate key (unique / generated-column unique), `1452` foreign key, `3819` CHECK constraint violated, `1213` deadlock, `1205` lock wait timeout, `1644` user `SIGNAL` (the status-write trigger). Laravel maps 1062 to `UniqueConstraintViolationException`.

---

## R1 Concurrency — exactly one winner

PHP runs one request per process, so a real race needs **two processes or two connections**. `RefreshDatabase` wraps the test in a transaction that a second connection cannot see, so concurrency files use `DatabaseMigrations` (or `DatabaseTruncation`) and commit their fixtures.

**Two processes** (closest to production):

```php
uses(DatabaseMigrations::class)->group('serial');

it('lets only one of two orders take the last coupon use (spec 10 test 6)', function () {
    $coupon = Coupon::factory()->active()->create(['usage_limit' => 1]);
    $cartA = cartFor('01711111111'); $cartB = cartFor('01811111111');

    // tests/Support/race.php runs a closure in N child processes started together (proc_open + a barrier file)
    $results = race([
        fn () => app(OrderCreationService::class)->createOrder(orderInput($cartA, 'LASTONE')),
        fn () => app(OrderCreationService::class)->createOrder(orderInput($cartB, 'LASTONE')),
    ]);

    expect(collect($results)->where('ok', true))->toHaveCount(1);
    expect(collect($results)->firstWhere('ok', false)['code'])->toBe('USAGE_LIMIT_REACHED');
    // Persisted truth, not just return values:
    expect(CouponUsage::where('coupon_id', $coupon->id)->count())->toBe(1);
    expect($coupon->fresh()->usage_count)->toBe(1);
});
```

- After the race, always assert the database: the counter never exceeds its limit, exactly one row exists, stock never goes negative, exactly one side effect happened (stock decremented once, one fake HTTP call).
- Keep the fan-out small (2–8); shared MySQL test servers have low connection caps.

**Deterministic interleaving** — to prove the service's locking statement really serializes access, use a second named connection (`config(['database.connections.mysql_b' => config('database.connections.mysql')])`):

```php
DB::connection('mysql')->beginTransaction();
DB::connection('mysql')->select('SELECT stock_quantity FROM product_variants WHERE id = ? FOR UPDATE', [$v]);

DB::connection('mysql_b')->statement('SET SESSION innodb_lock_wait_timeout = 1');
DB::connection('mysql_b')->beginTransaction();
expect(fn () => DB::connection('mysql_b')
        ->select('SELECT stock_quantity FROM product_variants WHERE id = ? FOR UPDATE', [$v]))
    ->toThrow(QueryException::class, 'Lock wait timeout');   // 1205: B really waited on A's row lock

DB::connection('mysql_b')->rollBack();
DB::connection('mysql')->rollBack();
```

Use this to check that the statement the service issues takes the lock it claims to. Don't re-implement the service inside the test.

## R2 Deadlock-free lock ordering (spec 05 test 15)

```php
it('two decrements over the same variants in opposite order never deadlock (spec 05 test 15)', function () {
    foreach (range(1, 10) as $round) {
        resetStock([$v1 => 5, $v2 => 5]);
        $results = race([
            fn () => decrementInTransaction([[$v1, 1], [$v2, 1]]),
            fn () => decrementInTransaction([[$v2, 1], [$v1, 1]]),
        ]);
        foreach ($results as $r) {
            expect($r['mysql_code'] ?? null)->not->toBe(1213);
        }
    }
})->group('serial');
```

A deadlock needs an unlucky interleaving, so one pass can succeed by chance. Loop it. This is the test that fails if the `variant_id` sort is ever dropped.

## R3 Atomicity — injecting a failure into a real transaction

"A forced failure at step N leaves nothing" (spec 11 test 5, spec 08 test 11, spec 09 test 10, spec 15 test 5, spec 12's cascades) needs a failure *inside* the real transaction.

**Option A — database-level (preferred when step N writes a table):** a temporary trigger on the test database.

```php
/** $table and $event are hard-coded literals from the test — identifiers can't be bound. */
function failWritesTo(string $table, string $event): Closure
{
    DB::unprepared("CREATE TRIGGER test_injected_failure BEFORE {$event} ON {$table}
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected failure'");
    return fn () => DB::unprepared('DROP TRIGGER IF EXISTS test_injected_failure');
}

it('a failure writing :table (:event) leaves no order, item, usage or cart conversion (spec 11 test 5)',
    function (string $table, string $event) {
        $before = snapshotCounts();            // orders, order_items, coupon_usages, converted carts…
        $undo = failWritesTo($table, $event);
        try {
            expect(fn () => app(OrderCreationService::class)->createOrder(validInput()))->toThrow(QueryException::class);
        } finally {
            $undo();
        }
        expect(snapshotCounts())->toEqual($before);
    })->with([['orders', 'INSERT'], ['coupon_usages', 'INSERT'], ['coupons', 'UPDATE']]);
```

- `CREATE TRIGGER` is DDL and commits implicitly in MySQL, so this file uses `DatabaseMigrations`/`DatabaseTruncation`, not `RefreshDatabase`.
- Map each step in the spec's transaction outline to the table and statement it writes. The rows above are placeholders.
- The trigger fires for **every** writer, including fixture setup. Arrange first, install, act, remove in `finally`.
- If the service catches the error internally and still commits, that is a finding: the test asserts the documented outcome.

**Option B — class-level (for steps that aren't table writes: a courier call, a file write, dispatching an event):** swap the collaborator in the container for a real instance wrapped with a switch.

```php
$this->app->extend(StorageService::class, fn (StorageService $real) => new class($real) extends StorageService {
    public bool $fail = false;
    public function __construct(private StorageService $inner) {}
    public function storeImage(...$args): StorageObject {
        if ($this->fail) throw new RuntimeException('injected upload failure');
        return $this->inner->storeImage(...$args);
    }
});
```

For HTTP calls, `Http::fake()` with a `Http::response(…, 500)` or a thrown `ConnectionException` is the injection point (R12).

## R4 Time — server clock, expiry, windows

First find where "now" is evaluated. Read the implementation.

- **In PHP** (`now()`, `Carbon::now()` inside a service): `$this->travelTo(Carbon::parse('2026-06-01 00:00:00', 'UTC'))`, `$this->travel(11)->minutes()`, and `$this->travelBack()`. Laravel's helpers move Carbon only; they don't freeze PHP's `time()`, so services must use `now()`.
- **In SQL** (`CURRENT_TIMESTAMP(6)` defaults or `NOW()` in a query): travel cannot move the MySQL clock. **Backdate the row** instead:
  ```php
  DB::update('UPDATE one_time_codes SET created_at = ?, expires_at = ? WHERE id = ?',
      [now()->subMinutes(11), now()->subMinute(), $otpId]);
  ```
  Prefer services that pass `now()` from PHP into queries, so one clock decides.
- **Time zone**: the app runs in UTC (`APP_TIMEZONE=UTC`, MySQL session `+00:00`). Business days are Asia/Dhaka (UTC+6). Test both sides of a Dhaka midnight (e.g. 17:59:59 and 18:00:00 UTC) for anything bucketed by day (spec 20).
- **"Server time only"** (§8.5, §13.7a): a body carrying `now`, `timestamp`, `clientTime`, or similar is rejected with 400 `VALIDATION_ERROR` naming the field (the unknown-field rule). Then prove behaviour follows the server clock.
- **Boundaries**: test exactly at `starts_at`/`ends_at`/expiry and one unit either side, per the PRD's inclusive/exclusive wording.
- **Durations from the PRD** (defaults): OTP expiry 10 min; OTP requests max 3 per account per 15 min; 5 wrong attempts per OTP (§2.5). Signed-URL TTLs and stale-order thresholds come from config. Read the configured value; don't hard-code a guess.

## R5 Money — exact decimals and the PRD's worked examples

- `decimal:2` casts return **strings** (`'500.00'`). Assert money as exact strings. Never `toEqualWithDelta`, never compare floats. Arithmetic in the code under test uses `brick/math` `BigDecimal`.
- Rounding is **half-up to 2 decimals, in exactly one function** (spec 10's resolution of §8.14a), so preview and placement revalidation cannot disagree by a taka.

| Case | Expected | Source / why |
| --- | --- | --- |
| 20% of ৳2,500 | discount ৳500.00 | §8.14a example |
| 20% of ৳2,500 with ৳300 cap | discount ৳300.00 | §8.14a example |
| ৳500 fixed on ৳200 subtotal | discount ৳200.00, discounted subtotal ৳0.00 | §8.14b example (clamp) |
| 10% of ৳3,000, shipping ৳100 | discount ৳300.00, total ৳2,800.00 | §8.14c — shipping added after, never discounted |
| ৳3,000 − ৳600 + ৳100 | total ৳2,500.00 | §8.15c composition |
| 7.5% of ৳1,333 | discount ৳99.98 | exact value 99.975 → half-up; PHP `round(1333 * 0.075, 2)` on a float can give 99.97 |
| 3 × ৳1,299.99 | line total ৳3,899.97 | `1299.99 * 3` is `3899.9700000000003` as a float (spec 09 test 4) |

- Boundaries (§8.10): exactly at the minimum order passes; one taka below fails with the exact §8.22 message. Test the cap at and above it.
- Total composition (§8.15c, spec 11 test 11): assert every stored component, and that the database `CHECK` rejects an inconsistent row inserted directly (S3, MySQL 3819). `amount_due` for bKash and the COD amount equal `total_amount` (§8.16a/b).
- Shipping (spec 21): the discount applies before shipping; shipping is never part of `eligible_subtotal` and cannot make a coupon qualify (§8.10); `FREE_OVER_THRESHOLD` is tested exactly at the threshold.

## R6 Leak guards — exact key sets

```php
/** Sorted dotted paths of every leaf, e.g. ['items[].name', 'items[].price', 'total']. */
function keyPaths(mixed $value, string $prefix = ''): array
{
    if (is_array($value) && array_is_list($value)) {
        return $value ? keyPaths($value[0], $prefix.'[]') : [$prefix];
    }
    if (is_array($value)) {
        $paths = [];
        foreach ($value as $key => $child) {
            $path = $prefix === '' ? $key : "{$prefix}.{$key}";
            $leaves = keyPaths($child, $path);
            array_push($paths, ...($leaves ?: [$path]));
        }
        return $paths;
    }
    return $prefix === '' ? [] : [$prefix];
}

// Transcribed from the spec's projection definition — not from app/.
const TRACK_ORDER_PATHS = ['courierName', 'events[].description', 'events[].occurredAt', 'events[].status', /* … */];

$paths = keyPaths($response->json('data'));
sort($paths);
expect($paths)->toBe(collect(TRACK_ORDER_PATHS)->sort()->values()->all());
expect($response->getContent())->not->toContain($fixture->phone_number);
```

- For Blade pages, assert the **view data** (`$response->viewData('product')`) by key set, and the HTML by value checks (`assertDontSee($internalId)`).
- Exact equality of sorted paths, so a new field fails the test. `assertJsonMissing` lists and `assertJson` subset checks both pass when an unexpected field appears; don't use them as leak guards.
- Fill the fixture with non-null values for optional fields, so an absent-because-null key can't hide a leak.
- Add value checks for specific sensitive fixture values: phone, Transaction ID, `raw_result` marker, admin note text.
- Move `keyPaths` to `tests/Support/` when a second suite needs it.

## R7 Non-enumeration — indistinguishable responses

```php
function comparable(TestResponse $r): array
{
    $body = $r->json() ?? ['html' => preg_replace('/name="_token" value="[^"]+"/', '', $r->getContent())];
    unset($body['requestId']);
    return ['status' => $r->status(), 'body' => $body, 'retryAfter' => $r->headers->get('Retry-After')];
}

$unknown = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
    ->post('/orders/lookup', ['order_number' => 'ORD-2026-999999', 'phone_number' => '01711111111']);
$mismatched = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
    ->post('/orders/lookup', ['order_number' => $real->order_number, 'phone_number' => '01822222222']);

expect(comparable($mismatched))->toEqual(comparable($unknown));
```

- Write one test per surface the specs list, because each is an independent leak: forgot-password, login (unknown vs guest vs wrong password), claim-request, coupon validate (nonexistent vs disabled vs archived), Track Order (unknown, foreign, malformed-but-valid-shaped), guest lookup, payment submission with the wrong phone (spec 11 test 22), and 429 bodies.
- Give each case its own rate-limit budget (a different `REMOTE_ADDR`). Otherwise one side gets 429 and the comparison is meaningless.
- Strip per-request noise (CSRF token, request id) before comparing HTML.
- Don't assert timing equality (it's flaky). If a spec requires uniform work (e.g. a dummy `Hash::check` for unknown users), test that mechanism instead.

## R8 Rate limits — the under/over pair, keying, `Retry-After`

- Thresholds are config-driven (§11.3). Lower them in the test: `config()->set('frabrilike.rate_limits.admin_login.max', 2)` before the requests. Never loop hundreds of requests or wait out a real window; use `$this->travel()` to cross a window.
- **Client IP**: vary RFC 5737 addresses with `withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])`. Add the inverse test: without a trusted proxy configured, sending `X-Forwarded-For` does **not** change the key.
- **The pair per limiter**: the limit-th request succeeds; the next returns 429 `RATE_LIMITED` with a `Retry-After` consistent with the configured window.
- **Composite keying** (§11.2): one identifier from rotating IPs is still limited; one IP cycling identifiers is still bounded by the IP budget; a second legitimate user behind the same IP isn't locked out by the first user's per-account exhaustion.
- A 429 body is identical for existing and non-existent identifiers (R7). A 429ed request writes no business row (count before/after).
- The rejection is recorded with limiter, endpoint and IP in `audit_logs`, and the identifier is **hashed**. Assert the plaintext identifier is absent from the stored row.
- Limiter state lives in the `cache` table. `RefreshDatabase` resets it between tests; in other files call `RateLimiter::clear($key)` or `Cache::flush()` in `beforeEach`. Independent limiters (Track Order vs guest lookup, §4.16): exhausting one leaves the other usable.
- **Shared store** (spec 04 test 13): a counter written through one application instance is seen by a fresh `$this->refreshApplication()` — proving it isn't in memory.

## R9 RBAC matrix harness (+ guards and CSRF)

- **Oracle**: the §5.18 transcription `MATRIX` lives in `tests/Support/RbacMatrix.php`, used by the permission-seed test and every admin suite. The independence that matters is test-vs-app, not test-vs-test.
- **Route table**: map each permission key to a route it gates, transcribed from the spec's route list, e.g. `['key' => 'order.confirm', 'method' => 'post', 'uri' => fn ($o) => "/admin/orders/{$o->order_number}/confirm"]`.
- **Actors** (factories): Admin; a default Manager (no grants); a Manager granted the one `ASSIGNED` key under test (grant and revoke through the real `ManagerService` path); a customer user; nobody. Fixture staff must have `must_change_password = false`, or every call is answered by `RequirePasswordChanged`.
- **Guards**: authenticate with `actingAs($user, 'admin')` / `actingAs($user, 'customer')`. Guard separation test: `actingAs($customer, 'customer')` on every `/admin/*` route → 401 / redirect to `/admin/login`.
- **A denial must be denied for the right reason**: assert the 403's `error.code` (`FORBIDDEN`), not just the status. A denial caused by `PASSWORD_CHANGE_REQUIRED` makes a permission test pass vacuously.
- **CSRF**: Laravel skips CSRF in the test client by default. One test per state-changing route family re-enables it (a test-only middleware alias or `$this->withMiddleware()` on a fresh request without `_token`) and expects **419**; webhooks are asserted to be outside the `web` group and to require their signature/token instead.
- **Per row** (Pest dataset over `MATRIX`):
  - Admin is allowed.
  - Manager `YES` is allowed.
  - Manager `NO` gets 403 — **even after a `user_permissions` row is inserted directly** (spec 03 test 14: stray grants are ignored).
  - Manager `ASSIGNED` gets 403 ungranted, is allowed once granted, and gets 403 again after revoke.
  - "Allowed" means *not* 401/403: `expect($r->status())->not->toBeIn([401, 403])`. The controller may legitimately 400/404 on a minimal body, so each route also needs one fully valid happy-path test elsewhere.
- **Hierarchy rules** (§5.11, §5.14, §5.15 rules 4/6/7, §5.12.3) get one test per attempted action. Assert the response, **and** that nothing changed, **and** the audit row the spec requires. The protected system Admin is tested through every Manager-management route, including as Admin (spec 03 test 6).
- Never stub `PermissionService`, the gates, or the guards.

## R10 State-machine harness

**Transcribe §5.21 into the test as data** (a PHP array dataset): each order edge with its method and its §5.21.9 actor (user or system), plus the payment and shipment edges. Cross-check your transcription against these counts:

| Table | Source | Edges |
| --- | --- | --- |
| bKash order | §5.21.1 | 7 |
| COD order | §5.21.3 | 7 |
| bKash payment | §5.21.2 | 3 (`PENDING_VERIFICATION → REJECTED`, `REJECTED → PENDING_VERIFICATION`, `PENDING_VERIFICATION → PAID_VERIFIED`) |
| COD payment | §5.21.3 | 2 (`PENDING_COLLECTION → PAID_COLLECTED`, `PENDING_COLLECTION → REJECTED`, manual) |
| Shipment | §5.21.4–5.21.6 | 11, including `CREATION_FAILED → CREATING` and `DELIVERY_FAILED → IN_TRANSIT` |

The PRD's labels `PAID / VERIFIED` and `PAID / COLLECTED` are the enum values `PAID_VERIFIED` and `PAID_COLLECTED` (spec 11). The counts are a check on your transcription, not a substitute for reading the sections.

- **Invalid transitions are the complement.** §5.21.10's list is examples, not the full set. For each method, every `(from, to)` where `from` is reachable for that method and `to` is any order status, minus the valid edges and minus self-pairs, is its own named dataset case asserting `InvalidTransition` with all three statuses unchanged. Also include targets that aren't order statuses (`SHIPPED`, `IN_TRANSIT`), which must be rejected (the enum cast itself rejects unknown strings). Terminal states (`DELIVERED`, `CANCELLED`, `RETURNED`) have no outgoing order edges in v1; there is no `DELIVERED → RETURNED` (§5.21.7).
- **Self-pairs are covered separately**: a repeated user action is `INVALID_TRANSITION` (two rapid confirms: spec 13 test 12), while a repeated courier-sync update is a silent no-op (§4.6, R11).
- **Reaching a state**: the status-write guard blocks direct `UPDATE`s, and a direct write would skip the side effects a real state carries (stock, history). Write `driveTo(Order $order, OrderStatus $target)`: BFS over the transcribed table from the method's initial status, applying each hop through the real `OrderStateMachine` with a permitted actor.
- **Per valid edge, assert**:
  - the new status;
  - the other two statuses unchanged, unless the edge is a documented cascade;
  - exactly one new `order_status_history` row (previous, new, actor type and user, timestamp, reason where required);
  - its side effects — stock decremented at `CONFIRMED`; restored on `CANCELLED`/`RETURNED` from `CONFIRMED` or `PROCESSING`, and **never** from pre-`CONFIRMED` states; coupon usage never restored (§8.27).
- **Cascades** (shipment `DELIVERED` → order `DELIVERED`; shipment `RETURNED` → order `RETURNED`) are atomic. Inject a failure into the order-status write (R3) and assert the shipment status didn't move either.
- **Non-cascades**: shipment `CREATION_FAILED` or `DELIVERY_FAILED`, and bKash payment `REJECTED`, leave the order status and a verified payment untouched (§5.21.2, §5.21.5, §5.21.6). No order is auto-cancelled.
- **Actor type**: a user cannot perform a system-only transition (`PROCESSING → DELIVERED`, sync-driven shipment edges), and the system cannot perform a user-only one.
- **Authorization** (§5.21.9): a structurally valid transition by a caller without the matching permission is rejected. Pair it with R9.
- **Direct-write guard**: `DB::update('UPDATE orders SET order_status = ? WHERE id = ?', ['DELIVERED', $id])` fails with MySQL 1644 (`SIGNAL`); and right after a successful transition on the same connection, the same raw update still fails (the session variable was cleared). On a host without triggers, the fallback is asserted instead: an Eloquent status write outside the state machine throws, and the `arch()` test (R14) passes.
- **Parity**: run a representative edge set for guest and registered customers (dataset over both); results must be identical (§5.21).
- **COD discrepancy** (§5.21.3) is computed from `DELIVERED` + `PENDING_COLLECTION` and stored nowhere. Assert no column holds it (`Schema::getColumnListing('orders')`), and that manual resolution to `PAID_COLLECTED` or `REJECTED` keeps `DELIVERED`.

## R11 Idempotency and replay

- **Same input twice**: the state after the second call equals the state after the first, with no duplicate history, usage, shipment, or event rows. Count them.
- **Out of order**: a newer courier status then an older one → no regression, and no history row for the stale event (§4.6). Webhook plus polling delivering the same transition → applied once (spec 15 test 3).
- **Idempotency key** (spec 11 test 4): a replay returns the same order number and creates one order; concurrent duplicates (R1) create one order; the same key with a different body is rejected with the spec's error. These are three separate tests.
- **Seeders and migrations**: run twice (`$this->seed()` twice; `Artisan::call('migrate')` reports nothing to do), and concurrently for the Admin seeder (§5.12.2, R1) → exactly one row, no error on the second run.
- **Import (spec 23)**: `legacy:import` twice on a fresh database yields the same counts; a second run on a non-empty database refuses to start.

## R12 External providers — `Http::fake()` and recorded fixtures

- **CLAUDE.md §6: never invent a provider's API.** Adapter tests use recorded fixtures of real provider responses, taken from the provider's official documentation or a sandbox (the original suites' fixtures in `backend/tests/fixtures/` can be reused). Store them in `tests/fixtures/<provider>/` with a `SOURCE.md` giving the URL and date for each file. If no real fixture is available, the test is a **gap** in the report, not a made-up payload.
- Identifiers that must look like a provider's (zone, consignment, merchant) are synthetic `TEST-ONLY-…` values.
- **Fake at the HTTP boundary**: `Http::fake(['api-hermes.pathao.com/*' => Http::response(json_decode(file_get_contents($fixture), true), 200)])`, with `Http::preventStrayRequests()` in `TestCase`. The service and adapter under test run for real.
- **Assert calls**: `Http::assertSentCount(1)` (exactly one call; no automatic retry, spec 14 test 4) and `Http::assertSent(fn (Request $r) => …)` for the payload.
- **Outbound payloads**:
  - Assert minimality by exact key set (R6) — the risk check sends only the normalized phone (§7.9).
  - Meta identifiers are hashed after Meta's normalization (§6.5).
  - No password, OTP, token, Transaction ID, or payment proof is sent (§6.6).
- **Failure modes per provider**: HTTP 500, timeout (`Http::fake(fn () => throw new ConnectionException('timeout'))`), malformed body, unknown status value. Each has a documented outcome (`CHECK_FAILED`, `CREATION_FAILED`, `SKIPPED`, "ignored, not guessed"). Never wait out a real timeout.
- **Contract suite** (spec 14 test 10): a dataset over the registered adapters runs the same contract assertions against every adapter, so a third courier inherits the suite.
- **Pathao token single-flight**: two concurrent token refreshes (R1, two processes) make one token request (`Cache::lock`).

## R13 Post-commit side effects and failure isolation

- **`Purchase` fires on `CONFIRMED` exactly once** (§6.3). With `Event::fake([OrderConfirmed::class])` / `Queue::fake()` or by counting `meta_event_log` rows, check each stage:
  - after placement: 0;
  - after payment verification: 0;
  - after confirm: 1 per enabled pixel;
  - after a rejected re-confirm: still 1;
  - after cancel or return: still 1 — no reversal event.
- **After commit**: dispatch inside a transaction that then rolls back → nothing queued (`ShouldDispatchAfterCommit`).
- **A throwing or hanging Meta call must neither roll back nor delay the transition** (§6.8; spec 12 test 16, spec 18 test 11). With the sync queue, make `Http::fake()` return 500, and separately throw a `ConnectionException`. Then assert the transition committed, stock decremented, history was written, and the failure was recorded as `FAILED`. `SendMetaEvent::$tries` is `1`.
- **Duplicate emission is blocked by the unique index**: insert the same `purchase_once_key` twice at the data layer and expect MySQL 1062.

## R14 Source-scan and `arch()` invariants

Prefer Pest's `arch()` expectations; fall back to a source scan (walk `app/`/`resources/`, filter, match, assert `$offenders === []` so a failure names the files).

| Invariant | Source | How |
| --- | --- | --- |
| Only the auth services call `Hash::make`/`Hash::check` | §11.7 | scan |
| No code logs a password field | §5.12.1 | scan + R16 |
| `env()` is only called inside `config/` | CLAUDE.md §4 | `arch()->expect('App')->not->toUse('env')` |
| Only `OrderStateMachine` writes status columns | spec 12 | scan for `order_status`/`payment_status`/`shipment_status` writes outside it |
| No secret config (`database.*`, `services.*`) reaches a view | CLAUDE.md §3 | scan `resources/views` for `config('services.` / `config('database.` |
| `wa.me` appears only in `WhatsAppLink`; `whatsapp_number` only there and in `config/site.php` | spec 19 tests 11–12 | scan |
| No placeholder brand ("Fashion Store", "Clothing Store", "E-commerce Platform") in views, mail or config | CLAUDE.md §0 | scan |
| Meta event names come only from `MetaEvent` | spec 18 test 15 | scan for string literals |
| Category, search, related-products, and homepage carousels render the one `<x-product-card>` | spec 07 test 15, spec 17 test 17 | rendered-HTML check for the component's `data-component` hook |
| Controllers don't use `DB::` or build queries | `backend` skill §2 | `arch()->expect('App\Http\Controllers')->not->toUse('Illuminate\Support\Facades\DB')` |

- Regex scans are heuristics. Keep patterns specific, put the rule in the assertion message, and pair the scan with a behavioural test where one is possible.

## R15 Mass-assignment and unknown-field negative tests

```php
it('ignores is_system_admin in user creation and rejects it at the API (spec 02/03)', function () {
    $user = app(UserService::class)->create(['role' => 'ADMIN', 'user_identifier' => 'admin03',
                                             'password' => 'Str0ngPassword!', 'is_system_admin' => true]);
    expect($user->fresh()->is_system_admin)->toBeFalse();          // not in $fillable

    $this->actingAs(admin(), 'admin')
        ->postJson('/admin/managers', ['user_identifier' => 'm9', 'password' => 'Str0ngPassword!', 'role' => 'ADMIN'])
        ->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');   // unknown field rejected
});
```

Use it for fields a caller must never set — `role`, `is_system_admin`, statuses, prices, totals, generated columns — at both levels: the model ignores it (`$fillable`/`$guarded`) and the Form Request rejects it.

## R16 Log and error-message hygiene

- Error messages never echo the rejected value. An unexpected 500 returns only the generic "An unexpected error occurred." (spec 01 test 4).
- **Capturing logs**: `Log::spy()` then `Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx) => …)`, or point the `testing` log channel at a temp file and read it. Assert the plaintext secret is absent and the redaction marker present:

  ```php
  Log::spy();
  // … act …
  Log::shouldNotHaveReceived('info', fn ($m, $ctx = []) => str_contains(json_encode($ctx), $plaintextPassword));
  ```

- Prefer asserting a stored audit row over log text where the spec defines one. Spec 04's rate-limit rejection record is an audit row.

## R17 Keeping transcribed oracles and enum parity in step

- `RbacMatrix` ↔ §5.18. The enum-parity test ↔ every value set: for each PHP backed enum mapped to a column, the column's `CHECK (… IN (…))` lists exactly the enum's cases (read the CHECK from `information_schema.CHECK_CONSTRAINTS`). The state-machine tables in your spec 12 suite ↔ §5.21.
- **A migration that adds a value** must update both the CHECK and the enum. The parity test fails until it does; that is the design, not a flake.
- **When the PRD changes** (e.g. the COD cancellation edges added to §5.21.3/§5.21.8), update the transcription in the test together with the implementation. Never edit a transcription to match the code.

## R18 Sabotage check — proving a test can fail

A test that has never failed hasn't shown it can. For each tier-1/2 guard a suite exists to protect, do one check. Guards include a permission check (`can:` middleware or `authorize()`), a transition-table entry, the coupon `usage_count < usage_limit` condition, a revalidation call, a `lockForUpdate()`, and a generated-column unique.

1. **Record the file's state**: `git diff --stat -- <file>`, and `bak=$(mktemp) && cp <file> "$bak"`.
2. **Break it**: make one minimal edit that disables the guard — delete the check, add the illegal edge, or drop `lockForUpdate()`.
3. **Run only the protecting tests**: `php artisan test tests/<path>Test.php --filter="<name>"`. They **must fail**. If they pass, the test doesn't exercise the guard; fix the test.
4. **Restore**: `cp "$bak" <file> && cmp "$bak" <file> && rm "$bak"`, then confirm `git diff --stat -- <file>` matches step 1.
5. **Never restore with** `git checkout`, `git restore`, `git stash`, or `git reset`: they also discard the user's uncommitted work in that file. Don't sabotage a file another agent may be editing concurrently.

Report each check: the file, the guard, and the test that caught it.
