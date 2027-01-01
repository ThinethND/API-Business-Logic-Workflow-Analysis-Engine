"""Run the whole pipeline.

    python run.py corpus/vulnshop      --tags tags/vulnshop_manual_tags.json
    python run.py corpus/guide_example --tags tags/guide_example_manual_tags.json
    python run.py corpus/vulnshop --llm          # once call_llm() is connected to a provider
    python run.py ../benchmarks/vapi/vapi --parse-only --schema ../benchmarks/vapi/database/vapi.sql
    python run.py corpus/vulnshop --tags tags/vulnshop_manual_tags.json --strict   # used by CI
"""
import argparse
import json
import sys
from pathlib import Path

from engine.evaluate import evaluate
from engine.stage1_parse import parse_app
from engine.stage2_tag import tag_llm, tag_manual
from engine.stage3_graph import build_rsg, lifecycles, to_dot
from engine.stage4_rules import load_rules, run_rules
from engine.stage5_report import render_markdown

ROOT = Path(__file__).resolve().parent


def save(path: Path, data) -> None:
    text = data if isinstance(data, str) else json.dumps(data, indent=2)
    path.write_text(text, encoding="utf-8")


def main():
    ap = argparse.ArgumentParser(description="API Business-Logic & Workflow Analysis Engine (POC)")
    ap.add_argument("app", help="folder containing routes/api.php, app/Http/Controllers and (ideally) database/migrations")
    ap.add_argument("--tags", help="manual tags JSON (Stage 2 stand-in)")
    ap.add_argument("--llm", action="store_true", help="use the LLM tagger for Stage 2")
    ap.add_argument("--rules", default=str(ROOT / "rules" / "rules.yaml"))
    ap.add_argument("--out", default=str(ROOT / "out"))
    ap.add_argument("--schema", nargs="*", default=[], help="extra SQL schema files (CREATE TABLE ...)")
    ap.add_argument("--parse-only", action="store_true", help="run Stage 1 only and report what the parser could read")
    ap.add_argument("--strict", action="store_true", help="exit with code 1 if any FP or FN (used by CI)")
    args = ap.parse_args()
    if not args.parse_only and not args.llm and not args.tags:
        ap.error("give --tags FILE, --llm, or --parse-only")

    out = Path(args.out)
    out.mkdir(parents=True, exist_ok=True)
    app_name = Path(args.app).name

    endpoints, models, stats = parse_app(args.app, args.schema)               # Stage 0-1
    save(out / "endpoints.json", endpoints)
    save(out / "models.json", models)
    print(f"Stage 1: {stats['routes']} routes, {stats['handlers_found']} handlers read "
          f"({stats['closure_routes']} closures), {stats['models']} models, "
          f"{stats['custom_middleware']} custom middleware, "
          f"{stats['skipped_resource_routes']} unused resource routes skipped")
    if args.parse_only:
        missing = [e["id"] for e in endpoints if not e.get("facts")]
        for item in missing:
            print("  handler not found:", item)
        return

    tags = tag_llm(endpoints) if args.llm else tag_manual(endpoints, args.tags)   # Stage 2
    save(out / "tags.json", tags)

    rsg = build_rsg(endpoints, tags, models)                                  # Stage 3
    save(out / "lifecycles.json", lifecycles(rsg))

    rules = load_rules(args.rules)                                            # Stage 4
    findings = run_rules(endpoints, tags, models, rsg, rules)
    save(out / "findings.json", findings)
    save(out / "rsg.dot", to_dot(rsg, {f["endpoint"] for f in findings if f["vuln_type"] == "WORKFLOW"}))

    save(out / "report.md", render_markdown(app_name, findings, len(endpoints)))   # Stage 5

    print(f"{len(endpoints)} endpoints, {len(models)} models, "
          f"{rsg.number_of_edges()} state-graph edges, {len(findings)} findings\n")
    for f in findings:
        print(f"  [{f['severity']:6}] {f['vuln_type']:8} {f['endpoint']:34} {f['rule_id']}")

    gt = Path(args.app) / "ground_truth.json"
    if gt.exists():                                                           # Stage 7 (mini)
        result = evaluate(findings, str(gt), {r["vuln_type"] for r in rules})
        save(out / "eval.json", result)
        print(f"\nvs ground truth ({', '.join(result['scored_types'])}): "
              f"TP={result['tp']} FP={result['fp']} FN={result['fn']}  "
              f"precision={result['precision']} recall={result['recall']} F1={result['f1']}")
        for item in result["false_positives"]:
            print("  false positive:", item)
        for item in result["missed"]:
            print("  missed:", item)
        for item in result["out_of_scope"]:
            print("  labelled but not scored (no rule for this type yet):", item)
        if args.strict and (result["fp"] or result["fn"]):
            sys.exit(1)


if __name__ == "__main__":
    main()
