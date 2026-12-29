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

## `models.json` (Stage 1, from migrations)

```json
{
  "Order": {
    "table": "orders",
    "state_field": "status",
    "states": ["created", "paid", "shipped", "refunded"],
    "initial_state": "created",
    "owner_column": "user_id",
    "user_owned": true
  }
}
```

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
