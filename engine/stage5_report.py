"""Stage 5: report. Template explanations for now; `explain()` becomes an LLM call later,
with these templates kept as the fallback (Guide 11.5).

The LLM will receive the structured finding (rule, evidence, source) - never the whole codebase -
so its job is only to put a deterministic finding into plain language.
"""
TEMPLATES = {
    "BOLA": (
        "`{endpoint}` loads the {resource} record named by the `{id_param}` in the URL, but never checks that the "
        "record belongs to the logged-in user. Any authenticated user can act on someone else's "
        "{resource} by changing that value.",
        "Add an ownership check (`$model->user_id === $request->user()->id`), a policy "
        "(`$this->authorize(...)`), or load it through the user's relation "
        "(`$request->user()->{plural}()->findOrFail(...)`).",
    ),
    "BFLA": (
        "`{endpoint}` is a staff/admin action on {resource}, but neither its route middleware nor "
        "its code checks the caller's role or permission. Any logged-in user can call it.",
        "Put the route inside the `role:admin` group, add `->middleware('role:admin')`, or check a Gate/policy.",
    ),
    "WORKFLOW": (
        "`{endpoint}` moves a {resource} to `{resulting_state}` without checking its current state. "
        "The code allows this from: {can_fire_from}, so steps of the workflow can be skipped or reversed.",
        "Reject the request (HTTP 409) unless the {resource} is in the state this step should start from.",
    ),
}


def explain(f: dict) -> tuple[str, str]:
    ev = f["evidence"]
    t = ev["tags"]
    fields = {
        **t,
        "endpoint": f["endpoint"],
        "plural": t["resource"].lower() + "s",
        "can_fire_from": ", ".join(f"`{s}`" for s in (ev.get("graph") or {}).get("can_fire_from", [])) or "any state",
    }
    what, fix = TEMPLATES[f["vuln_type"]]
    return what.format(**fields), fix.format(**fields)


def render_markdown(app: str, findings: list[dict], endpoint_count: int) -> str:
    out = [f"# Business-logic scan: {app}", "",
           f"Endpoints analysed: **{endpoint_count}** | Findings: **{len(findings)}**", ""]
    order = {"high": 0, "medium": 1, "low": 2}
    for i, f in enumerate(sorted(findings, key=lambda x: (order[x["severity"]], x["endpoint"])), 1):
        what, fix = explain(f)
        ev = f["evidence"]
        out += [
            f"## {i}. [{f['severity'].upper()}] {f['vuln_type']}: `{f['endpoint']}`",
            f"**Rule:** {f['rule_id']}: {f['rule_name']}  ",
            f"**Classification:** {f['cwe']}, OWASP {f['owasp']}  ",
            f"**Location:** `{f['location']}` ({f['handler']})",
            "", what, "",
            f"**Evidence:** expected one of `{ev['expected_any_of']}`; found `{ev['guards_found'] or 'none'}`; "
            f"middleware `{ev['middleware']}`.", "",
            f"**Fix:** {fix}", "",
            "```php", f["source"].rstrip(), "```", "",
        ]
    return "\n".join(out)
