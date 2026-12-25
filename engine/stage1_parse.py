"""Stage 0-1: run the PHP extractor on an uploaded Laravel app and normalise its output."""
import json
import subprocess
from pathlib import Path

PARSER = Path(__file__).resolve().parent.parent / "parser" / "extract.php"

ROLE_MIDDLEWARE = ("role:", "admin", "can:", "ability:", "permission:")
VERIFIED_MIDDLEWARE = ("verified",)


def run_extractor(app_root: str) -> dict:
    result = subprocess.run(
        ["php", str(PARSER), app_root], capture_output=True, text=True, check=False
    )
    if result.returncode != 0:
        raise RuntimeError(f"PHP extractor failed:\n{result.stderr}")
    return json.loads(result.stdout)


def guard_kinds(endpoint: dict) -> set[str]:
    """Every kind of protection we can see for this endpoint: in-method guards plus route middleware."""
    kinds: set[str] = set()
    facts = endpoint.get("facts") or {}
    for guard in facts.get("guards", []):
        kinds.update(guard["kinds"])
    if facts.get("scoped_query"):
        kinds.add("scoped_query")
    for mw in endpoint.get("middleware", []):
        if mw.startswith(ROLE_MIDDLEWARE):
            kinds.add("role")
        if mw.startswith(VERIFIED_MIDDLEWARE):
            kinds.add("verification")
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


def parse_app(app_root: str) -> tuple[list[dict], dict[str, dict]]:
    """Returns (endpoints, models). models comes from the app's migrations; it may be empty."""
    data = run_extractor(app_root)
    endpoints = data["endpoints"]
    for ep in endpoints:
        ep["guard_kinds"] = sorted(guard_kinds(ep))
        ep["checked_states"] = checked_states(ep)
    return endpoints, data.get("models") or {}
