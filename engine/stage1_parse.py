"""Stage 0-1: run the PHP extractor on an uploaded Laravel app and normalise its output."""
import json
import subprocess
from pathlib import Path

PARSER = Path(__file__).resolve().parent.parent / "parser" / "extract.php"

ROLE_MIDDLEWARE = ("role:", "admin", "can:", "ability:", "permission:")
VERIFIED_MIDDLEWARE = ("verified",)
AUTH_MIDDLEWARE = ("auth",)          # auth, auth:sanctum, auth:api ...


def run_extractor(app_root: str, extra_sql: list[str] | None = None) -> dict:
    cmd = ["php", str(PARSER), app_root, *(extra_sql or [])]
    result = subprocess.run(cmd, capture_output=True, text=True, encoding="utf-8", check=False)
    if result.returncode != 0:
        raise RuntimeError(f"PHP extractor failed:\n{result.stderr}")
    return json.loads(result.stdout)


def split_middleware(mw: str) -> tuple[str, list[str]]:
    """'lab.basic:App\\Models\\API5Users,owned' -> ('lab.basic', ['App\\Models\\API5Users', 'owned'])"""
    alias, _, params = mw.partition(":")
    return alias, (params.split(",") if params else [])


def middleware_kinds(mw: str, middleware_info: dict) -> set[str]:
    """Guard kinds one route middleware provides: built-in names plus what custom ones were found to check."""
    kinds: set[str] = set()
    alias, params = split_middleware(mw)
    if mw.startswith(ROLE_MIDDLEWARE):
        kinds.add("role")
    if mw.startswith(VERIFIED_MIDDLEWARE):
        kinds.add("verification")
    if alias.startswith(AUTH_MIDDLEWARE):
        kinds.add("authenticated")
    info = middleware_info.get(alias)
    if info:
        kinds.update(info.get("always", []))
        for cond in info.get("conditional", []):
            i = cond["param_index"]
            if i < len(params) and params[i] == cond["equals"]:
                kinds.update(cond["kinds"])
    return kinds


def guard_kinds(endpoint: dict, middleware_info: dict) -> set[str]:
    """Every kind of protection we can see for this endpoint: in-code guards plus route middleware."""
    kinds: set[str] = set()
    facts = endpoint.get("facts") or {}
    for guard in facts.get("guards", []):
        kinds.update(guard["kinds"])
    if facts.get("scoped_query"):
        kinds.add("scoped_query")
    for mw in endpoint.get("middleware", []):
        kinds.update(middleware_kinds(mw, middleware_info))
    kinds.discard("other")
    return kinds


def checked_states(endpoint: dict) -> list[str]:
    """The state values this endpoint's code compares against, e.g. ['paid']."""
    values: list[str] = []
    for guard in (endpoint.get("facts") or {}).get("guards", []):
        for value in guard.get("states", []):
            if value not in values:
                values.append(value)
    return values


def parse_app(app_root: str, extra_sql: list[str] | None = None) -> tuple[list[dict], dict[str, dict], dict]:
    """Returns (endpoints, models, stats).

    models comes from model classes, migrations and SQL schema files; it may be empty.
    stats summarises how much of the app the parser could read.
    """
    data = run_extractor(app_root, extra_sql)
    middleware_info = data.get("middleware") or {}
    endpoints = data["endpoints"]
    for ep in endpoints:
        ep["guard_kinds"] = sorted(guard_kinds(ep, middleware_info))
        ep["checked_states"] = checked_states(ep)
    stats = {
        "routes": len(endpoints),
        "handlers_found": sum(1 for e in endpoints if e.get("facts")),
        "closure_routes": sum(1 for e in endpoints if e.get("handler_kind") == "closure"),
        "models": len(data.get("models") or {}),
        "custom_middleware": len(middleware_info),
        "skipped_resource_routes": len(data.get("skipped_resource_routes") or []),
    }
    return endpoints, data.get("models") or {}, stats
