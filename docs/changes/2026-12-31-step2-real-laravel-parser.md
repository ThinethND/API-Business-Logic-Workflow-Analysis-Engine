# Branch `feature/step2-real-laravel-parser` (31 Dec 2026)

## Why

Running the Step 1 parser on vAPI (third-party Laravel code) showed that it could read **0 of 33**
route handlers. Real projects use Laravel features our own test apps never used. This branch adds them.

| | Before | After |
|---|---|---|
| vAPI handlers read | 0 of 33 | **33 of 33** (1 closure) |
| vAPI models found | 5 (migrations only) | **18** (model classes + `vapi.sql`) |
| vAPI custom middleware understood | 0 | **15 aliases**, incl. `lab.basic:...,owned` = ownership check |
| Development apps | 2 apps, 11 bugs | 3 apps, **14 of 14** bugs, 0 false alarms |
| Automatic testing | none | **GitHub Actions CI** on every push |

The engine's **rules did not change**. vAPI is our test set, so nothing in the rules was tuned to it.
Only the parser learned to *read* more Laravel syntax, and that syntax is checked with our own new
development app (`corpus/laravel_patterns`), not with vAPI.

---

## 1. `parser/extract.php` (Stage 1)

The file is reorganised into sections: helpers, routes, code facts, FormRequests, middleware, models/tables, run.

### Route styles (lines 26–269)

**`resolveHandler()` (line 146) — new.** Works out which code a route runs. Every common Laravel style:

| Style | Example | Result |
|---|---|---|
| Array (Laravel 8+) | `[OrderController::class, 'show']` | `OrderController@show` |
| **String (Laravel ≤ 7)** | `'App\Http\Controllers\OrderController@show'` | `OrderController@show` ← why vAPI failed |
| **Invokable controller** | `AdminTicketController::class` | `AdminTicketController@__invoke` |
| **Controller group** (Laravel 9+) | `Route::controller(X::class)->group(...)` + `'close'` | `X@close` |
| **Closure** | `function (Request $r) { ... }` | `closure@routes/api.php:<line>` |

`shortClass()` (line 66) turns `App\Http\Controllers\OrderController` into `OrderController`.

**`resourceRoutes()` (line 193) — new.** One line `Route::apiResource('invoices', InvoiceController::class)`
creates 5 routes in Laravel. This function creates the same ones:

| Action | Route |
|---|---|
| index | `GET /invoices` |
| store | `POST /invoices` |
| show | `GET /invoices/{invoice}` |
| update | `PUT /invoices/{invoice}` |
| destroy | `DELETE /invoices/{invoice}` |

`Route::resource` adds `create` and `edit` (HTML form pages). `->only([...])` / `->except([...])` are applied,
and nested names work (`users.posts` → `/users/{user}/posts/{post}`). The `{invoice}` name comes from
`singular()` (line 94), the same way Laravel names it.

**`makeRoute()` (line 173) — new.** Builds one route record. All route styles go through it, so every
route has the same fields. New field: `handler_kind` (`method` or `closure`).

**`walkRoutes()` (line 224)** now also tracks the current `Route::controller(...)` group, and stops at
`apiResource` / `resource` to expand it.

### Code facts (lines 271–395)

**`analyzeFunction()` (line 306)** was `analyzeMethod()`. It now accepts any PHP function (`FunctionLike`),
so the same analysis runs on controller methods, **closures**, middleware `handle()` and FormRequest
`authorize()`. New: typed parameters ending in `Request` (except plain `Request`) are recorded as
`form_requests` instead of being mistaken for models.

**`classifyCondition()` (line 271)** recognises more ownership checks: any comparison with the logged-in
user's id (`$request->user()->id`, `auth()->id()`, `Auth::id()`), not only `user_id` comparisons.
This is needed for user tables, where the check is `$user->id === $request->user()->id`. Role checks
now also include `hasPermission`, `is_admin` and `can(`.

**`rejects()` (line 293)** also counts `$this->reject(...)`-style helper calls as rejecting the request.

### FormRequests (line 416) — new

`formRequestGuards()` reads every class in `app/Http/Requests/`. If `authorize()` returns anything other
than a plain `true`, it is a guard. Its return expression is classified like an `if` condition:

```php
return $this->user()->id === $this->route('invoice')->user_id;   // -> ownership
return $this->user()->isAdmin();                                  // -> role
```

These guards are added to the endpoint with `"source": "form-request"`. Without this, both endpoints in
`laravel_patterns` would be **false alarms**, because the check is not in the controller.

### Custom middleware (lines 443–519) — new

**`analyzeMiddleware()`** reads the alias list in `app/Http/Kernel.php` (`$routeMiddleware`, or
`$middlewareAliases` in newer Laravel), finds each class in `app/Http/Middleware/`, and analyses its
`handle()` method with **`middlewareChecks()`**:

- **`always`**: if `handle()` rejects requests at all, the middleware gives `authenticated`, plus any
  role/ownership/state kinds found in those conditions.
- **`conditional`**: checks that only happen when a route passes a certain parameter. Example from vAPI:

```php
public function handle(Request $request, Closure $next, string $modelClass, string $mode = 'any')
{
    ...
    if ($mode === 'owned') {
        $query->where('id', $request->route('id'));   // -> ownership, when $mode is 'owned'
    }
```

Route parameters start after `$request, $next`, so `$mode` is parameter index 1. A route with
`lab.basic:App\Models\API5Users,owned` gets `ownership`; one with `lab.basic:App\Models\API1Users` doesn't.

### Models and tables (lines 521–650) — rewritten

The parser now builds a list of **tables** first, from two sources, then joins them with **model classes**:

| Function | Reads |
|---|---|
| `tablesFromMigrations()` (line 521) | `Schema::create(...)` in `database/migrations/` (as before) |
| **`tablesFromSql()`** (line 562) — new | `CREATE TABLE` in `database/*.sql` and any files passed on the command line |
| **`modelClasses()`** (line 596) — new | `class X extends Model` / `Authenticatable` in `app/Models/` and `app/` (old Laravel), with `$table` if set |
| **`modelToTable()`** (line 109) — new | Laravel's default table name: `API1Users` → `a_p_i1_users`, `OrderItem` → `order_items` |
| **`buildModels()`** / `finishModel()` (lines 616, 632) | Join classes and tables; tables without a class get a name from the table |

**User tables are owned by the user they describe.** A table with a `password` column, or a model extending
`Authenticatable`, gets `owner_column: "id"` and `user_owned: true`. Reason: "user A reads user B's profile"
is a BOLA bug even though there is no `user_id` column.

### Command line

`php extract.php <app> [extra.sql ...]`: extra SQL schema files can be passed after the app folder
(vAPI's `vapi.sql` lives outside the Laravel folder).

### Output

New top-level key `middleware` (see `docs/design/data-formats.md`).

---

## 2. `engine/stage1_parse.py`

| Function | Change |
|---|---|
| `run_extractor()` | Passes extra SQL files; reads output as UTF-8 |
| **`split_middleware()`** — new | `'lab.basic:App\Models\API5Users,owned'` → `('lab.basic', ['App\Models\API5Users', 'owned'])` |
| **`middleware_kinds()`** — new | Guard kinds from one route middleware: built-in names (`role:`, `verified`, `auth`) plus custom aliases' `always` and matching `conditional` kinds |
| `guard_kinds()` | Uses `middleware_kinds()` for every route middleware |
| `parse_app()` | Takes `extra_sql`; returns **three** values: `(endpoints, models, stats)`. `stats` counts routes, handlers read, closures, models and custom middleware |

## 3. `run.py`

| New option | What it does |
|---|---|
| `--parse-only` | Runs Stage 1 only and lists any route whose handler wasn't found. No tags needed, so it works on any Laravel app |
| `--schema FILE ...` | Extra SQL schema files |
| `--strict` | Exit code 1 on any false positive or miss. Used by CI |

It also prints a Stage 1 summary line on every run.

## 4. New development app: `corpus/laravel_patterns`

8 endpoints, written to cover each new route style once, with labels written **before** running:

| Endpoint | Style | Expected |
|---|---|---|
| `GET /health` | closure | safe |
| `GET /invoices` | apiResource index, scoped query | safe |
| `GET /invoices/{invoice}` | apiResource show + **FormRequest ownership** | safe |
| `DELETE /invoices/{invoice}` | apiResource destroy, no check | **BOLA** |
| `POST /tickets/{ticket}/close` | controller group, ownership + state checks | safe |
| `POST /tickets/{ticket}/reopen` | controller group, ownership only | **WORKFLOW** |
| `POST /tickets/{ticket}/assign` | string syntax + **FormRequest admin check** | safe |
| `DELETE /admin/tickets/{ticket}` | invokable controller, no role check | **BFLA** |

Result: **TP=3 FP=0 FN=0.** Tags: `tags/laravel_patterns_manual_tags.json`.

## 5. CI: `.github/workflows/ci.yml`

On every push and pull request, GitHub starts a fresh Linux machine and:
1. checks out the code
2. installs PHP 8.2 + Composer, runs `composer install` in `parser/`
3. installs Python 3.12 and `requirements.txt`
4. runs the three development apps with `--strict`

If any app has a false positive or a miss, that step fails and GitHub shows a **red ✗** on the commit and the PR.
A **green ✓** means the engine still finds all 14 bugs with no false alarms.

## 6. Documentation

`README.md` (run commands, test apps, layout), `docs/design/data-formats.md` (new fields + `middleware`),
`CHANGELOG.md`, `docs/status/` (status map + history row).

---

## Update 1 Jan 2027: tested on four more real projects

vAPI alone was not enough evidence, so the parser was run (without changing any code first) on four large,
well-known open-source Laravel apps. It exposed four general Laravel patterns it did not handle:

| App | Before the fix | Cause | After the fix |
|---|---|---|---|
| BookStack | 85 routes, **0** handlers | Controllers live outside `app/Http/Controllers` (`app/Entities/Controllers`) | 85 of 85 |
| Snipe-IT | **0** routes | Old group syntax `Route::group(['prefix' => 'v1', 'middleware' => [...]], function () {...})` | 289 of 289 |
| Monica | 257 routes, 232 handlers | Two controllers with the same short name in different folders (`Api\Auth\RegistrationController`, `App\Auth\RegistrationController`) | 257 of 257 |
| Koel | no route file found | API routes are in `routes/api.base.php`, not `routes/api.php` | 177 of 177 |
| vAPI | 33 of 33 | — | 33 of 33 |

**Total: 5 real apps, 841 endpoints, every handler found.**

### The four fixes (all in `parser/extract.php`)

1. **Full class names (`parseResolved()`).** Every file is now parsed with php-parser's `NameResolver`, which
   turns short names into full names using the file's `namespace` and `use` lines
   (`Api\ProfileController::class` → `App\Http\Controllers\Api\ProfileController`). Routes store
   `controller_fqcn`, and `findController()` looks a controller up by full name first, short name second.
   This fixes same-name controllers in different folders.
2. **Controllers anywhere under `app/`.** The controller index now covers every PHP file in `app/`, keyed by
   full class name. Files the parser cannot read are skipped instead of stopping the run.
3. **Array-style groups.** `walkRoutes()` reads `Route::group([...], function () {...})` attributes:
   `prefix`, `middleware` and `namespace`. `Route::namespace('Api')->group(...)` also works, and string
   handlers without a namespace (`'UserController@show'`) get the group's namespace via `qualify()`.
   Arrow-function groups (`->group(fn () => ...)`) are read too.
4. **Other API route files.** If there is no `routes/api.php`, every `routes/api*.php` file is read.
   Each route records `routes_file`; closure handlers are named `closure@<file>:<line>`.

### Unused resource routes are skipped

`Route::resource('accessories', ...)` registers all seven standard actions, even if the controller only
defines some of them. Snipe-IT (57) and Koel (26) have such routes: calling them would just fail, so they
are **not real endpoints**. The parser now drops a resource route when its controller exists but the method
does not, and reports the count (`skipped_resource_routes`, printed as "unused resource routes skipped").

### Reading is not the same as understanding (next gap)

BookStack checks permissions through its own helper methods, e.g. `$this->checkOwnablePermission(...)`
(61 calls) and `$this->checkPermission(...)` (22 calls), and through visibility-filtered queries
(`findVisibleByIdOrFail`). Stage 1 does not yet follow such helpers into the base controller, so on BookStack
the rules would report false alarms. Following method calls (inter-procedural guard detection) is the next
parser task.

## Known gaps

- Laravel 11 registers middleware aliases in `bootstrap/app.php`, not `Kernel.php`: not read yet.
- Policy classes' contents (`app/Policies/`): `$this->authorize()` counts as a guard, but which check the
  policy really does isn't read.
- `Order::where('user_id', ...)->firstOrFail()` style ownership isn't recognised yet.
- Guards inside helper methods (`$this->checkPermission(...)` defined in a base controller) and in
  visibility-filtered query methods are not followed yet (see BookStack above).
- `web.php` routes aren't read (API routes only, by design for now).

## How to check

```powershell
python run.py corpus/vulnshop         --tags tags/vulnshop_manual_tags.json --strict
python run.py corpus/guide_example    --tags tags/guide_example_manual_tags.json --out out/guide_example --strict
python run.py corpus/laravel_patterns --tags tags/laravel_patterns_manual_tags.json --out out/laravel_patterns --strict
#  -> TP=6, TP=5, TP=3, all FP=0 FN=0

python run.py "..\benchmarks\vapi\vapi" --parse-only --schema "..\benchmarks\vapi\database\vapi.sql" --out out/vapi
#  -> Stage 1: 33 routes, 33 handlers read (1 closures), 18 models, 15 custom middleware
```
(Adjust the vAPI path to where you cloned it.)

After pushing, open the **Actions** tab on GitHub to watch CI run.
