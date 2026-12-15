"""Stage 5: report. For now, template explanations; swap `explain()` for an LLM call (26-27 Dec).

The LLM will receive the structured finding (rule, evidence, source) - never the whole codebase -
so its job is only to put a deterministic finding into plain language.
"""
TEMPLATES = {
    "BOLA": (
        "`{endpoint}` loads a {resource} by the id in the URL but never checks that the record "
        "belongs to the logged-in user. Any authenticated user can act on someone else's {resource} "
        "by changing the id.",
        "Add an ownership check (`$model->user_id === $request->user()->id`), a policy "
        "(`$this->authorize(...)`), or load through the user's relation (`$request->user()->{plural}()->findOrFail($id)`).",
    ),
    "BFLA": (
        "`{endpoint}` performs an admin-only action ({action} on {resource}) but neither its route "
        "middleware nor its code checks the caller's role. Any authenticated user can call it.",
        "Move the route into the `role:admin` group or add `->middleware('role:admin')` / a Gate check.",
    ),
    "STATE": (
        "`{endpoint}` moves a {resource} to `{to_state}`, which should only happen from `{from_state}`, "
        "but the code never checks the current state. The workflow can be skipped or reversed.",
        "Reject the request unless `$model->status === '{from_state}'` (return 409).",
    ),
    "PRECOND": (
        "`{endpoint}` lets a user {action} a {resource} without checking that their email is verified.",
        "Add the `verified` middleware to the route or check `$user->hasVerifiedEmail()`.",
    ),
}


def explain(f: dict) -> tuple[str, str]:
    t = f["evidence"]["tags"]
    fields = {**t, "endpoint": f["endpoint"], "plural": t["resource"].lower() + "s"}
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
