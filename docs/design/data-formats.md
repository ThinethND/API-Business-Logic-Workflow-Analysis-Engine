# Data formats

Every stage writes JSON to `out/`. These are the formats, with real values from `corpus/guide_example`.

## `endpoints.json` (Stage 1)

One object per route.

```json
{
  "id": "POST /orders/{order}/ship",
  "method": "POST",
  "path": "/orders/{order}/ship",
  "path_params": ["order"],
  "controller": "OrderController",
  "action": "ship",
  "middleware": ["auth:sanctum"],
  "has_id_param": true,
  "handler": "OrderController@ship",
  "facts": {
    "file": "app/Http/Controllers/OrderController.php",
    "start_line": 36,
    "bound_models": [{"param": "order", "model": "Order"}],
    "model_loads": [{"model": "Order", "by": "$order", "via": "route-binding"}],
    "field_writes": [{"field": "status", "value": "shipped"}],
    "guards": [],
    "scoped_query": false,
    "source": "public function ship(Request $request, Order $order) { ... }"
  },
  "guard_kinds": [],
  "checked_states": []
}
```

| Field | Meaning |
|---|---|
| `guards` | `if` blocks that reject the request, `abort_if`, `$this->authorize()`, Gate calls. Each has `kinds` (ownership, state, role, policy, verification) and, for state checks, `states` |
| `guard_kinds` | All guard kinds for the endpoint, including from route middleware (`role:admin` → `role`) |
| `checked_states` | State values the code compares against, e.g. `["paid"]` |

### Added in Step 2

| Field | Meaning |
|---|---|
| `handler_kind` | `method` (controller method) or `closure` (code written inside `routes/api.php`) |
| `handler` | `Controller@method`, or `closure@routes/api.php:<line>` for closures |
| `facts.form_requests` | FormRequest classes the handler receives, e.g. `["AssignTicketRequest"]`. Guards from their `authorize()` are added to `guards` with `"source": "form-request"` |
| `guards[].source` | `code` (in the handler) or `form-request` |
| `controller_fqcn` | Full class name, e.g. `App\\Http\\Controllers\\Api\\ProfileController` |
| `routes_file` | Route file the route came from, e.g. `routes/api.php` |
| `from_resource` | `true` if the route was created by `Route::resource` / `apiResource` |

The parser output also has `skipped_resource_routes`: resource routes dropped because the controller does not
define that method.

Route middleware also adds guard kinds. Built-in names: `role:` / `can:` → `role`, `verified` → `verification`,
`auth` → `authenticated`. Custom aliases are looked up in the top-level `middleware` object below.

## `middleware` (Stage 1, from `app/Http/Kernel.php`)

Printed by the parser next to `endpoints` and `models`; used by Stage 1 to work out each route's guard kinds.

```json
{
  "lab.basic": {
    "class": "BasicHeaderAuth",
    "file": "app/Http/Middleware/Lab/BasicHeaderAuth.php",
    "always": ["authenticated"],
    "conditional": [{"param": "mode", "param_index": 1, "equals": "owned", "kinds": ["ownership"]}]
  }
}
```

`conditional` means: when a route uses `lab.basic:App\Models\API5Users,owned`, the second parameter is `owned`,
so this route also gets an `ownership` check.

## `models.json` (Stage 1, from model classes, migrations and SQL files)

```json
{
  "Order": {
    "table": "orders",
    "state_field": "status",
    "states": ["created", "paid", "shipped", "refunded"],
    "initial_state": "created",
    "owner_column": "user_id",
    "user_owned": true,
    "is_user_table": false,
    "schema_source": "migration:2026_01_01_000001_create_orders_table.php",
    "model_file": null
  }
}
```

Model names come from model classes (`class Order extends Model`, with `$table` if set), otherwise from the
table name. A user table (has a `password` column, or the model extends `Authenticatable`) is owned by the
user it describes: `owner_column` is `id`.

## `tags.json` (Stage 2)

Tag format v2 (Implementation Guide 8.6). Describes intent only, never vulnerability.

```json
{
  "POST /orders/{order}/ship": {
    "resource": "Order",
    "action": "update-state",
    "resulting_state": "shipped",
    "id_param": "order",
    "is_privileged": true
  }
}
```

| Field | Allowed values |
|---|---|
| `action` | `create`, `read`, `update-state`, `delete` |
| `resulting_state` | a state name, or `null` |
| `id_param` | a path parameter name, or `null` |
| `is_privileged` | `true` if only staff/admins should call it |

## `lifecycles.json` (Stage 3)

```json
{
  "Order": {
    "states": ["created", "paid", "shipped", "refunded"],
    "initial_state": "created",
    "transitions": [
      {"endpoint": "POST /orders/{order}/pay",  "from": "created", "to": "paid",    "confidence": "code"},
      {"endpoint": "POST /orders/{order}/ship", "from": "created", "to": "shipped", "confidence": "none"}
    ]
  }
}
```

`confidence`: `code` = the endpoint's own code checks this state; `none` = no check, so the code
allows the transition from any state; `create` = the record is created in this state.

## `findings.json` (Stage 4)

```json
{
  "rule_id": "WORKFLOW-01",
  "vuln_type": "WORKFLOW",
  "cwe": "CWE-841",
  "owasp": "API6:2023",
  "severity": "medium",
  "endpoint": "POST /orders/{order}/ship",
  "handler": "OrderController@ship",
  "location": "app/Http/Controllers/OrderController.php:36",
  "evidence": {
    "expected_any_of": ["state"],
    "guards_found": [],
    "graph": {"to_state": "shipped", "can_fire_from": ["created", "paid", "refunded"]}
  }
}
```

## `ground_truth.json` (per test app, written by hand **before** running the engine)

```json
{
  "app": "guide_example",
  "endpoints": [
    {"endpoint": "POST /orders/{order}/ship", "vulnerable": true, "vuln_type": "WORKFLOW", "cwe": "CWE-841"},
    {"endpoint": "POST /orders/{order}/pay",  "vulnerable": false}
  ]
}
```

## `eval.json` (Stage 7)

```json
{"tp": 5, "fp": 0, "fn": 0, "precision": 1.0, "recall": 1.0, "f1": 1.0,
 "false_positives": [], "missed": [], "out_of_scope": []}
```
