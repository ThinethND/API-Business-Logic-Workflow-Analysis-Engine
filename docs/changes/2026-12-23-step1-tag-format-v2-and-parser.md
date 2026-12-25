# Step 1 — Tag format v2, parser upgrade, guide example (23 Dec 2026)

## Summary

| | Before | After |
|---|---|---|
| Tag format | `actor`, `from_state`, `to_state`, `requires_verified` (our own) | `resource`, `action`, `resulting_state`, `id_param`, `is_privileged` (**Guide 8.6**) |
| Where the "from" state comes from | Typed by hand into the tag | **Stage 3 works it out** from the code and migrations |
| Parser reads | routes, controllers | routes, controllers, **migrations**; **route model binding**; **which state values are checked** |
| Rules | BOLA-001, BFLA-001, STATE-001, PRE-001 | **WORKFLOW-01, BOLA-01, BFLA-01** (the guide's three checks) |
| Test apps | vulnshop | vulnshop + **guide_example** (the guide's running example) |
| Results | vulnshop 7/7 | vulnshop **6/6** (+1 labelled PRECOND, not scored); guide_example **5/5**, matches Guide 10.4 exactly |

### Decisions taken (from our 21 Dec discussion)

1. **"User-owned" = the table has a `user_id` column in its migration.** Deterministic, comes from Stage 1, not from the LLM.
2. **No guessing the "from" state.** If the code checks the state, Stage 3 uses the checked value. If not, Stage 3 records that the code allows the transition from **every** state (Guide 9.5: "say so instead of guessing silently").
3. **Email-verification rule (PRE-001) dropped** to match the guide's three checks. The bug stays labelled in `ground_truth.json` and is printed as "not scored", so it isn't silently forgotten.

---

## Files changed

### 1. `parser/extract.php` (Stage 1) — the biggest change

**New constants (lines 21–22)**
- `STATE_FIELDS = ['status', 'state']`: column names treated as a lifecycle field.
- `OWNER_COLUMNS = ['user_id', 'owner_id', 'customer_id']`: a column with one of these names means "this record belongs to a user".

**Line 24 — Windows paths.** `rtrim($argv[1], '/\\')` now also strips a trailing backslash, so `corpus\vulnshop\` works on Windows.

**`tableToModel()` (line 73) — new.** Migrations name tables (`orders`), but tags name models (`Order`). This turns one into the other with simple English rules: `categories → Category`, `order_items → OrderItem`, `orders → Order`. *Limitation:* irregular plurals (`people`) aren't handled; fine for now.

**`walkRoutes()` — path parameters (lines 120, 125).**
```php
preg_match_all('/\{(\w+)\??\}/', $full, $m);   // "/orders/{order}/pay" -> ['order']
'path_params' => $m[1],
```
The regex finds every `{name}` (or optional `{name?}`) in the path. Stage 2's `id_param` should be one of these.

**`stateValues()` (line 150) — new.** Pulls the quoted values out of a state condition:
`$order->status !== 'paid'` → `['paid']`. This is what lets Stage 3 know *which* state an endpoint requires, not just *that* it checks one.

**`makeGuard()` (line 162) — new.** All guard records are now built by one function. If the guard is a state check, it adds the `states` list from `stateValues()`. Before, the same array-building code was repeated in four places.

**`analyzeMethod()` — route model binding (line 186 onwards).**
```php
foreach ($method->params as $param) {
    if (!$param->type instanceof Node\Name ...) continue;   // only typed parameters: Order $order
    $type = $param->type->getLast();                          // "Order"
    if (str_ends_with($type, 'Request')) continue;           // skip Request / FormRequest
    $facts['bound_models'][] = ['param' => 'order', 'model' => 'Order'];
    $facts['model_loads'][]  = [... 'via' => 'route-binding'];
}
```
In `ship(Request $request, Order $order)`, Laravel loads the Order from the URL automatically, so there's no `findOrFail` call to see. We now read the method's **parameter types** instead. Anything typed with a class name that doesn't end in `Request` is treated as a bound model.

**`analyzeMigrations()` (line 260) — new.** Reads every file in `database/migrations/` in filename order (which is the order Laravel runs them) and looks for:
```php
Schema::create('orders', function (Blueprint $table) {
    $table->foreignId('user_id')->constrained();                    // -> user_owned: true
    $table->enum('status', ['pending', 'paid', ...])->default('pending');
});                                                                  // -> states (in order), initial_state
```
For each table it records `states` (in the order written), `initial_state` (the `->default()` value, or the first state if there's no default), `owner_column` and `user_owned`.

**Line 340 — Windows paths again.** Converts `app\Http\Controllers\...` to forward slashes, so reports look the same on every OS.

**Output (line 357 onwards).** The JSON now has a third top-level key: `models`.

### 2. `engine/stage1_parse.py`

- **`checked_states()` — new.** Collects every state value from an endpoint's guards into one list, e.g. `['pending']`.
- **`parse_app()`** now returns **two** things: `(endpoints, models)`. Each endpoint also gets `checked_states`.

### 3. `engine/stage2_tag.py` (Stage 2)

- **`TagSchema` → `EndpointTag`**, with exactly the guide's fields. `action` only accepts `create | read | update-state | delete`; pydantic rejects anything else.
- **`TAG_FORMAT_VERSION = "2"`** is now part of the LLM cache key. If the format changes again, old cached answers are automatically ignored instead of being reused by mistake.
- **New prompt** asks for the five new fields and explains each one.
- **`call_llm()`** no longer calls Anthropic. It raises a clear error until we choose Groq, Gemini or Ollama. The `anthropic` package was removed from `requirements.txt` for the same reason.
- Files are read and written with `encoding="utf-8"`, which avoids Windows encoding errors.

### 4. `engine/stage3_graph.py` (Stage 3) — now does real inference

`build_rsg(endpoints, tags, models)` builds one lifecycle per resource:
- **Nodes** = the migration's states, in their written order, plus any `resulting_state` from tags that isn't in the migration.
- **Edges**, one per state an endpoint can start from:

| Situation | Edge starts from | `confidence` |
|---|---|---|
| `action` is `create` | `(new)` | `create` |
| The code checks the state (`checked_states = ['paid']`) | `paid` only | `code` |
| The code checks nothing, but the states are known | **every other state** | `none` |
| Nothing is known | `*` (any) | `none` |

The third row is the key idea: **the graph shows what the code really permits.** `cancel` in vulnshop checks no state, so the graph shows it can fire from `pending`, `paid`, `shipped` and `refunded`.

New helpers:
- **`transition_info()`**: per endpoint, `to_state`, `can_fire_from`, `confidence`. Stage 4 and the report use this.
- **`lifecycles()`**: the Guide 9.6 JSON output, saved as `out/lifecycles.json`.
- **`to_dot()`**: double circle = initial state, dashed = unguarded (`confidence: none`), red = a WORKFLOW finding.

### 5. `rules/rules.yaml` (Stage 4 rules)

| Rule | When | Needs one of |
|---|---|---|
| **WORKFLOW-01** (CWE-841) | `action = update-state` and `resulting_state` set; transitions only | `state` |
| **BOLA-01** (CWE-639) | has `id_param`, the model is `user_owned`, and **not** privileged | `ownership`, `policy`, `scoped_query` |
| **BFLA-01** (CWE-285) | `is_privileged = true` | `role`, `policy` |

**Why BOLA-01 excludes privileged endpoints:** staff shipping *any* customer's order is normal. The problem there is the missing *role* check (BFLA), not a missing ownership check. Without this condition, `ship` would get a wrong BOLA finding as well.

Rules can now also test `model.*` (from migrations) and `graph.*` (from Stage 3).

### 6. `engine/stage4_rules.py`

- `run_rules()` now also takes `models`, and builds a 4-part context for every endpoint: `route`, `tags`, `model`, `graph`.
- Findings' evidence now includes `checked_states`, the model summary and the graph info (`can_fire_from`).

### 7. `engine/stage5_report.py`

- Templates renamed to the guide's types: `BOLA`, `BFLA`, `WORKFLOW`; `PRECOND` removed.
- WORKFLOW explanations now list the states the code allows the transition from, e.g. "The code allows this from: `pending`, `paid`, `shipped`, `refunded`".

### 8. `engine/evaluate.py`

`evaluate()` takes a new argument, `scope_types`: the bug types that the loaded rules can detect. Labelled bugs of other types go to `out_of_scope` instead of counting as misses.

### 9. `run.py`

- Passes `models` through Stages 3 and 4.
- Saves two new outputs: `models.json` and `lifecycles.json`.
- Prints "labelled but not scored" lines.
- All files are written as UTF-8 through one `save()` helper.

### 10. Test data

| File | Change |
|---|---|
| `corpus/vulnshop/database/migrations/*.php` (4 new) | users, orders, subscriptions, posts, with `user_id` columns and status enums |
| `corpus/vulnshop/app/Http/Controllers/AdminController.php` | `deleteUser` now really deletes (`$user->delete()`) instead of setting `status = 'deleted'`. A hard delete has no lifecycle, so it's still labelled safe |
| `corpus/vulnshop/ground_truth.json` | `STATE` renamed to `WORKFLOW`; a note on the PRECOND label |
| `tags/vulnshop_manual_tags.json` | Rewritten in tag format v2 |
| `corpus/guide_example/` (new) | The guide's 5-endpoint running example, using route model binding |
| `tags/guide_example_manual_tags.json` (new) | Its tags |
| `.gitattributes` | `* text=auto eol=lf` (stops the CRLF warnings) |

---

## Known gaps (next steps)

- `PUT /posts/{id}` (editing content) is tagged `update-state` with `resulting_state: null`, because the guide's `action` list has no plain "update". We may want to add `update` to the format.
- `Order::create([... 'status' => 'created'])` isn't read as a state assignment yet; the tag supplies it.
- Not handled yet: `Route::apiResource`, FormRequest `authorize()`, policies' contents, `where(...)->firstOrFail()`, middleware in controller constructors.
- When the code checks the *wrong* state (e.g. ship checks `created` instead of `paid`), nothing flags it yet. That needs the expected from-state (Guide 9.5) and is the next Stage 3 task.

## How to check

```powershell
python run.py corpus/vulnshop --tags tags/vulnshop_manual_tags.json
#  -> 15 endpoints, 4 models, 10 state-graph edges, 6 findings
#  -> TP=6 FP=0 FN=0 ... labelled but not scored: ('POST /posts', 'PRECOND')

python run.py corpus/guide_example --tags tags/guide_example_manual_tags.json --out out/guide_example
#  -> 5 endpoints, 1 models, 8 state-graph edges, 5 findings
#  -> TP=5 FP=0 FN=0

dot -Tpng out/guide_example/rsg.dot -o out/guide_example/rsg.png
```
Open `out/lifecycles.json` and `out/models.json` to see the new Stage 1 and Stage 3 outputs.
