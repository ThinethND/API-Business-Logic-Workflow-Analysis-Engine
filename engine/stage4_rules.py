"""Stage 4: deterministic rule engine. No LLM in this stage - every finding traces to a YAML rule."""
from pathlib import Path

import yaml

from .stage3_graph import transition_info


def load_rules(path: str) -> list[dict]:
    return yaml.safe_load(Path(path).read_text(encoding="utf-8"))["rules"]


def _get(ctx: dict, dotted: str):
    value = ctx
    for part in dotted.split("."):
        value = value.get(part) if isinstance(value, dict) else None
    return value


def _matches(cond: dict, ctx: dict) -> bool:
    value = _get(ctx, cond["field"])
    if "equals" in cond:
        return value == cond["equals"]
    if "not_null" in cond:
        return (value is not None) == cond["not_null"]
    if "in" in cond:
        return value in cond["in"]
    raise ValueError(f"Unknown condition: {cond}")


def run_rules(endpoints: list[dict], tags: dict[str, dict], models: dict[str, dict],
              rsg, rules: list[dict]) -> list[dict]:
    graph = transition_info(rsg)
    findings = []

    for rule in rules:
        candidates = endpoints if rule["scope"] == "endpoint" else [e for e in endpoints if e["id"] in graph]
        for ep in candidates:
            tag = tags[ep["id"]]
            ctx = {
                "route": ep,
                "tags": tag,
                "model": models.get(tag["resource"]) or {},
                "graph": graph.get(ep["id"]) or {},
            }
            if not all(_matches(c, ctx) for c in rule["when"]):
                continue
            found = set(ep["guard_kinds"])
            if found & set(rule["require_any_guard"]):
                continue
            facts = ep.get("facts") or {}
            findings.append({
                "rule_id": rule["id"],
                "rule_name": rule["name"],
                "vuln_type": rule["vuln_type"],
                "cwe": rule["cwe"],
                "owasp": rule.get("owasp"),
                "severity": rule["severity"],
                "endpoint": ep["id"],
                "handler": ep["handler"],
                "location": f"{facts.get('file')}:{facts.get('start_line')}",
                "evidence": {
                    "expected_any_of": rule["require_any_guard"],
                    "guards_found": sorted(found),
                    "checked_states": ep["checked_states"],
                    "middleware": ep["middleware"],
                    "tags": tag,
                    "model": {k: ctx["model"].get(k) for k in ("table", "user_owned", "states")} if ctx["model"] else None,
                    "graph": ctx["graph"] or None,
                },
                "source": facts.get("source", ""),
            })
    return findings
